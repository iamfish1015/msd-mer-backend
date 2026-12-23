<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润/提成测算（1.0.269）· 编排服务
// | 范围：
// |   B1 业务员提成测算（PC 商户 / 小程序商户）：与结算同源（ProfitSimRules::staffAmountFor ← buildOne 复用；
// |      rateLimit/config 直接取结算仓储）；不落库、不写提成台账/钱包/order_profit；
// |   B2 分润规则试算（平台后台）：全部金额由 MeishidaProfitV2CalcRepository::simulate() 引擎计算
// |      （同 buildContext/pickRuleSet/resolveSegments/resolveStaff/allocate，整数分 + 闭合断言），
// |      本服务只做入参装配、结果整理、AI 解释与日志；不写快照/规则/业务表；
// |   AI 说明：复用既有 AiAssistModelClient（AIOKK/DeepSeek）+ AiProductLogRepository（eb_meishida_ai_prod_log）；
// |      失败/超时/无 key/预算尽/校验不过 → 规则模板回退（source=template），测算不受影响；
// |      日志 task=profit_sim_staff / profit_sim_rule（不新增表、不存 AI 文案/原始输入/PII）。
// | 开关：msd_ai_staff_profit_sim_enabled / msd_ai_profit_rule_sim_enabled（默认 0；systemConfigNoCache 直读）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\AiProductLogRepository;
use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use app\common\repositories\meishida\StaffCommissionRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class ProfitSimService
{
    // 开关 / 模型 / 预算 / 限流配置键（eb_system_config_value；config_key ≤ 32 字符）
    const CONFIG_STAFF_ENABLED = 'msd_ai_staff_profit_sim_enabled';
    const CONFIG_RULE_ENABLED = 'msd_ai_profit_rule_sim_enabled';
    const CONFIG_MODEL = 'msd_ai_profit_sim_model';
    const CONFIG_BUDGET = 'msd_ai_profit_sim_budget';
    const CONFIG_PRICE_IN = 'msd_ai_profit_sim_price_in';
    const CONFIG_PRICE_OUT = 'msd_ai_profit_sim_price_out';
    const CONFIG_RATE_PER_MIN = 'msd_ai_profit_sim_rate_per_min';

    const TASK_STAFF = 'profit_sim_staff';
    const TASK_RULE = 'profit_sim_rule';

    const CACHE_TTL = 300;
    const DEFAULT_BUDGET = 50.0;
    const DEFAULT_PRICE_IN = 2.0;
    const DEFAULT_PRICE_OUT = 8.0;
    const DEFAULT_RATE_PER_MIN = 12;
    const MODEL_MAX_TOKENS = 800;
    const MODEL_TIMEOUT = 8;
    const MODEL_CONNECT_TIMEOUT = 2;
    const MODEL_TEMPERATURE = 0.2;

    const DISCLAIMER_STAFF = '试算仅参考、不构成结算依据；实际以结算引擎/订单快照为准。';
    const DISCLAIMER_RULE = '试算仅参考、不构成结算依据；实际以分润引擎/订单快照为准。';

    /** @var AiAssistModelClient */
    private $model;
    /** @var AiProductLogRepository */
    private $logRepo;

    public function __construct(?AiAssistModelClient $model = null, ?AiProductLogRepository $logRepo = null)
    {
        $this->model = $model ?: new AiAssistModelClient(self::modelConfig());
        $this->logRepo = $logRepo ?: new AiProductLogRepository();
    }

    public function setModelClient(AiAssistModelClient $client): void
    {
        $this->model = $client;
    }

    public function setLogRepository(AiProductLogRepository $repo): void
    {
        $this->logRepo = $repo;
    }

    public function modelClient(): AiAssistModelClient
    {
        return $this->model;
    }

    /** 复用现有 AI 客户端；仅覆盖输出规模/温度/超时（单次 8s，避免长推理卡住测算） */
    public static function modelConfig(): array
    {
        $base = class_exists(AiAssistModelClient::class) ? AiAssistModelClient::defaultConfig() : [
            'provider' => 'aiokk', 'base_url' => 'https://api.deepseek.com', 'api_key' => '',
            'model' => 'deepseek-flash', 'connect_timeout' => 3, 'timeout' => 20,
            'max_tokens' => 2800, 'temperature' => 0.1,
        ];
        return array_merge($base, [
            'max_tokens' => self::MODEL_MAX_TOKENS,
            'temperature' => self::MODEL_TEMPERATURE,
            'timeout' => self::MODEL_TIMEOUT,
            'connect_timeout' => self::MODEL_CONNECT_TIMEOUT,
        ]);
    }

    // ================================================================ 配置 / 开关

    private function cfg(string $key, string $default = ''): string
    {
        try {
            $v = (string)systemConfigNoCache($key);
            return $v === '' ? $default : $v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public function staffEnabled(): bool
    {
        try {
            return $this->cfg(self::CONFIG_STAFF_ENABLED, '0') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function ruleEnabled(): bool
    {
        try {
            return $this->cfg(self::CONFIG_RULE_ENABLED, '0') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function modelEnabled(): bool
    {
        $v = $this->cfg(self::CONFIG_MODEL, '1');
        return $v === '' ? true : $v === '1';
    }

    /** 日预算（仅统计本功能两条 task；不占其它 AI 场景预算） */
    public function budgetInfo(): array
    {
        $daily = (float)$this->cfg(self::CONFIG_BUDGET, (string)self::DEFAULT_BUDGET);
        if ($daily <= 0) $daily = self::DEFAULT_BUDGET;
        $used = 0.0;
        try {
            $used = (float)Db::name('meishida_ai_prod_log')
                ->whereIn('task', [self::TASK_STAFF, self::TASK_RULE])
                ->where('create_time', '>=', date('Y-m-d 00:00:00'))
                ->sum('cost_est');
        } catch (\Throwable $e) {
            $used = 0.0;
        }
        $used = round(max(0.0, $used), 4);
        return [
            'daily_cny' => round($daily, 2),
            'used_cny' => $used,
            'remaining_cny' => round(max(0.0, $daily - $used), 4),
            'exhausted' => ($used >= $daily),
        ];
    }

    private function costEst(int $tokensIn, int $tokensOut): float
    {
        $pin = (float)$this->cfg(self::CONFIG_PRICE_IN, (string)self::DEFAULT_PRICE_IN);
        $pout = (float)$this->cfg(self::CONFIG_PRICE_OUT, (string)self::DEFAULT_PRICE_OUT);
        if ($pin < 0) $pin = self::DEFAULT_PRICE_IN;
        if ($pout < 0) $pout = self::DEFAULT_PRICE_OUT;
        return round(($tokensIn * $pin + $tokensOut * $pout) / 1000000, 4);
    }

    private function rateLimit(string $kind, int $id): string
    {
        $max = (int)$this->cfg(self::CONFIG_RATE_PER_MIN, (string)self::DEFAULT_RATE_PER_MIN);
        if ($max <= 0) $max = self::DEFAULT_RATE_PER_MIN;
        try {
            $key = 'msd:profit_sim:rl:' . $kind . ':' . $id . ':' . date('YmdHi');
            $n = (int)Cache::get($key, 0);
            if ($n >= $max) return 'rate_limited';
            Cache::set($key, $n + 1, 70);
        } catch (\Throwable $e) {
            // 缓存不可用时不拦截（测算可用优先）
        }
        return '';
    }

    private function cacheGet(string $key): ?array
    {
        try {
            $v = Cache::get($key);
            return is_array($v) ? $v : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function cacheSet(string $key, array $data): void
    {
        try {
            Cache::set($key, $data, self::CACHE_TTL);
        } catch (\Throwable $e) {
        }
    }

    private function elapsedMs(float $started): int
    {
        return (int)round((microtime(true) - $started) * 1000);
    }

    private function disabled(string $kind, string $reason = 'switch_off'): array
    {
        return [
            'enabled' => false,
            'reason' => $reason,
            'calc' => null,
            'ai' => ['available' => false, 'text' => '', 'source' => 'template', 'model' => '', 'cached' => false, 'fallback_reason' => $reason],
            'meta' => [
                'rule_version' => ProfitSimRules::RULE_VERSION,
                'prompt_version' => ProfitSimRules::PROMPT_VERSION,
                'template_version' => ProfitSimRules::TEMPLATE_VERSION,
                'latency_ms' => 0,
                'generated_at' => date('Y-m-d H:i:s'),
                'disclaimer' => $kind === 'rule' ? self::DISCLAIMER_RULE : self::DISCLAIMER_STAFF,
            ],
        ];
    }

    // ================================================================ B1 · 配置

    /** 业务员提成测算配置：开关 + 本店上限（结算同源）+ 可改默认值；不写库、不调模型、不占限流 */
    public function staffConfig(int $merId, int $uid, bool $canSave = true): array
    {
        if (!$this->staffEnabled()) {
            return [
                'enabled' => false,
                'reason' => 'switch_off',
                'limit' => null,
                'defaults' => null,
                'ai' => ['model_enabled' => false, 'budget' => null],
                'generated_at' => date('Y-m-d H:i:s'),
            ];
        }
        $commission = app()->make(StaffCommissionRepository::class);
        $limit = $commission->rateLimit($merId);
        $cfg = $commission->config();

        $defaults = ['order_amount' => 0.0, 'cost_amount' => 0.0, 'cost_module_amount' => 0.0, 'source_note' => '无历史数据，请手动填写'];
        try {
            $avgOrder = Db::name('store_order')->where('mer_id', $merId)->where('paid', 1)->where('is_del', 0)
                ->order('order_id desc')->limit(20)->avg('pay_price');
            $avgCost = Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
                ->where('cost', '>', 0)->avg('cost');
            $defaults['order_amount'] = round((float)$avgOrder, 2);
            $defaults['cost_amount'] = round((float)$avgCost, 2);
            $parts = [];
            if ((float)$avgOrder > 0) $parts[] = '订单金额取最近 20 笔已支付订单均价';
            if ((float)$avgCost > 0) $parts[] = '成本取本店商品平均成本';
            if ($parts) $defaults['source_note'] = implode('；', $parts) . '（可修改）';
        } catch (\Throwable $e) {
            // 默认值查询失败不阻塞
        }

        return [
            'enabled' => true,
            'reason' => '',
            'mer_id' => $merId,
            'can_save' => $canSave,
            'limit' => [
                'retention_rate' => round((float)($limit['retention_rate'] ?? 0), 2),
                'role_rate_total' => round(max(0.0, 100 - (float)($limit['retention_rate'] ?? 0)), 2),
                'cap_rate' => round((float)($limit['cap_rate'] ?? 0), 2),
                'max_rate_per_staff' => round((float)($limit['max_rate_per_staff'] ?? 0), 2),
                'max_rate' => round((float)($limit['max_rate'] ?? 0), 2),
                'max_ratio_of_retention' => round((float)($limit['max_ratio_of_retention'] ?? 0), 4),
                'allocated' => round((float)($limit['allocated'] ?? 0), 2),
                'remaining' => round((float)($limit['remaining'] ?? 0), 2),
                'ratio_max_allowed' => round(max(0.0, min((float)($limit['max_rate'] ?? 0), (float)($limit['remaining'] ?? 0))), 2),
                'rule_id' => (int)($limit['rule_id'] ?? 0),
                'rule_name' => (string)($limit['rule_name'] ?? ''),
            ],
            'cfg' => [
                'max_rate_per_staff' => round((float)($cfg['max_rate_per_staff'] ?? 0), 2),
                'max_ratio_of_retention' => round((float)($cfg['max_ratio_of_retention'] ?? 0), 4),
                'audit_ratio_of_retention' => round((float)($cfg['audit_ratio_of_retention'] ?? 0), 4),
                'settle_delay_days' => (int)($cfg['settle_delay_days'] ?? 0),
                'monthly_cap' => round((float)($cfg['monthly_cap'] ?? 0), 2),
                'self_deal_block' => !empty($cfg['self_deal_block']),
                'enabled' => !empty($cfg['enabled']),
            ],
            'defaults' => $defaults,
            'compare_default' => ProfitSimRules::STAFF_COMPARE_DEFAULT,
            'ai' => [
                'model_enabled' => $this->modelEnabled(),
                'budget' => $this->budgetInfo(),
            ],
            'rule_version' => ProfitSimRules::RULE_VERSION,
            'prompt_version' => ProfitSimRules::PROMPT_VERSION,
            'template_version' => ProfitSimRules::TEMPLATE_VERSION,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ================================================================ B1 · 试算

    /**
     * 业务员提成试算（不落库、不改配置、不写业务表；AI 仅解释）
     * @param array $raw 请求入参（见 ProfitSimRules::normalizeStaffRequest）
     */
    public function staffSimulate(int $merId, int $uid, array $raw, bool $canSave = true): array
    {
        if (!$this->staffEnabled()) {
            return $this->disabled('staff');
        }
        $t0 = microtime(true);
        $norm = ProfitSimRules::normalizeStaffRequest($raw);
        if (empty($norm['ok'])) {
            throw new ValidateException((string)$norm['error']);
        }
        $facts = $norm['facts'];

        $commission = app()->make(StaffCommissionRepository::class);
        $limit = $commission->rateLimit($merId);
        $cfg = $commission->config();
        $limit = $this->staffLimitForSim($merId, $limit, (int)$facts['staff_uid']);
        $calc = ProfitSimRules::staffCalc($facts, $limit, $cfg);

        $template = ProfitSimRules::staffTemplate($calc, $facts);
        $payload = ProfitSimRules::buildStaffAiPayload($facts, $calc);
        $ai = $this->explain('staff', $uid, $merId, $payload, $template, $facts, $calc);

        return [
            'enabled' => true,
            'reason' => '',
            'mer_id' => $merId,
            'can_save' => $canSave,
            'calc' => $calc,
            'ai' => $ai,
            'meta' => [
                'rule_version' => ProfitSimRules::RULE_VERSION,
                'prompt_version' => ProfitSimRules::PROMPT_VERSION,
                'template_version' => ProfitSimRules::TEMPLATE_VERSION,
                'latency_ms' => $this->elapsedMs($t0),
                'generated_at' => date('Y-m-d H:i:s'),
                'basis' => '提成基数=订单毛利 G；提成从商户留存支出；率上限/合计上限/订单级上限/同人/退款口径与结算代码一致（V2 快照单以快照为准）',
                'disclaimer' => self::DISCLAIMER_STAFF,
                'no_write' => true,
            ],
        ];
    }

    // ================================================================ B2 · 配置

    private function configCtx(array $over = []): array
    {
        return array_merge([
            'order_id' => 0, 'mer_id' => 0, 'buyer_uid' => 0, 'mer_city' => '',
            'now' => date('Y-m-d H:i:s'),
            'settle_amount' => 0.0, 'cost_amount' => 0.0, 'cost_module_amount' => 0.0, 'order_cost_amount' => 0.0,
            'category_ids' => [], 'product_ids' => [], 'skus' => [], 'order' => [],
        ], $over);
    }

    private function engineMode(): string
    {
        try {
            $v = Db::name('meishida_commission_config')->where('config_key', 'profit.engine_mode')->value('value');
            return $v === null || $v === '' ? 'off' : (string)$v;
        } catch (\Throwable $e) {
            return 'off';
        }
    }

    private function channelTreeRead(): bool
    {
        try {
            $v = Db::name('meishida_commission_config')->where('config_key', 'profit.channel_tree_read')->value('value');
            return (string)$v === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 分润规则试算配置：开关 + 当前 V2 引擎状态 + 生效规则集/段比例/渠道角色比例（只读）+ 上限/默认值。
     * 不写库、不调模型、不占限流。
     */
    public function ruleConfig(): array
    {
        /** @var MeishidaProfitV2CalcRepository $engine */
        $engine = app()->make(MeishidaProfitV2CalcRepository::class);
        $v2Enabled = false;
        try {
            $v2Enabled = (bool)$engine->enabled();
        } catch (\Throwable $e) {
            $v2Enabled = false;
        }
        $engineMode = $this->engineMode();
        $base = [
            'v2_enabled' => $v2Enabled,
            'engine_mode' => $engineMode,
            'channel_tree_read' => $this->channelTreeRead(),
            'engine_note' => '试算调用分润 V2 引擎同源计算（整数分、闭合断言）；不写快照、不改规则、不落库',
            'ai' => ['model_enabled' => $this->modelEnabled(), 'budget' => $this->budgetInfo()],
            'rule_version' => ProfitSimRules::RULE_VERSION,
            'prompt_version' => ProfitSimRules::PROMPT_VERSION,
            'template_version' => ProfitSimRules::TEMPLATE_VERSION,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        if (!$this->ruleEnabled()) {
            return array_merge([
                'enabled' => false,
                'reason' => 'switch_off',
                'active_set' => null,
                'sets' => [],
                'segment' => null,
                'channel_roles' => [],
                'role_types' => [],
                'defaults' => null,
                'staff_limit' => null,
            ], $base);
        }

        $warnings = [];
        $ctx = $this->configCtx(['mer_id' => 0]);
        $set = [];
        try {
            $set = $engine->pickRuleSet($ctx, $warnings);
        } catch (\Throwable $e) {
            $set = [];
        }
        $segments = ['ratios' => ['platform' => 0.0, 'channel' => 0.0]];
        $channelRules = [];
        try {
            $segments = $engine->resolveSegments($set, $ctx, $warnings);
            $channelRules = $engine->loadChannelRules($set, $ctx);
        } catch (\Throwable $e) {
            // 配置读取失败时回落默认值
        }
        $cfg = $engine->segmentConfig();

        // 角色名映射（只读）
        $roleNames = [];
        $roleTypes = [];
        try {
            $rtRows = Db::name('meishida_profit_role_type')->order('sort asc, role_type_id asc')->select()->toArray();
            foreach ($rtRows as $row) {
                $roleNames[(string)$row['role_key']] = (string)$row['role_name'];
                $roleTypes[] = [
                    'role_key' => (string)$row['role_key'],
                    'role_name' => (string)$row['role_name'],
                    'segment' => (string)$row['segment'],
                    'status' => (int)$row['status'],
                ];
            }
        } catch (\Throwable $e) {
        }

        // 渠道段内角色规则（全局规则，取每个角色命中的第一条；只读展示/试算覆盖用）
        $channelRoles = [];
        $seenRole = [];
        foreach ((array)$channelRules as $rule) {
            if ((string)($rule['rule_scope'] ?? '') !== 'global') continue;
            if ((string)($rule['subject_type'] ?? '') !== 'role_type') continue;
            $rk = (string)($rule['subject_id'] ?? '');
            if ($rk === '' || isset($seenRole[$rk])) continue;
            $seenRole[$rk] = true;
            $channelRoles[] = [
                'role_key' => $rk,
                'role_name' => $roleNames[$rk] ?? (string)($rule['rule_name'] ?? $rk),
                'value' => round((float)($rule['value'] ?? 0), 2),
                'value_base' => (string)($rule['value_base'] ?? 'segment'),
                'calc_type' => (string)($rule['calc_type'] ?? 'fixed_ratio'),
                'rule_id' => (int)($rule['rule_id'] ?? 0),
                'rule_name' => (string)($rule['rule_name'] ?? ''),
                'editable' => ((string)($rule['calc_type'] ?? '') === 'fixed_ratio'),
            ];
        }

        // 生效规则集列表（只读）
        $sets = [];
        try {
            $rows = Db::name('meishida_profit_rule_set')->where('status', 1)->where('is_del', 0)->where('audit_status', 1)
                ->where(function ($q) {
                    $now = date('Y-m-d H:i:s');
                    $q->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
                })->order('scope_type asc, version desc')->field('set_id,set_name,scope_type,scope_id,version,effective_from')->select()->toArray();
            foreach ($rows as $row) {
                $sets[] = [
                    'set_id' => (int)$row['set_id'],
                    'set_name' => (string)$row['set_name'],
                    'scope_type' => (string)$row['scope_type'],
                    'scope_id' => (int)$row['scope_id'],
                    'version' => (int)$row['version'],
                    'effective_from' => (string)($row['effective_from'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
        }

        $activeSet = null;
        if (!empty($set) && (int)($set['set_id'] ?? 0) > 0) {
            $activeSet = [
                'set_id' => (int)$set['set_id'],
                'set_name' => (string)($set['set_name'] ?? ''),
                'version' => (int)($set['version'] ?? 0),
                'scope_type' => (string)($set['scope_type'] ?? ''),
                'scope_id' => (int)($set['scope_id'] ?? 0),
                'source' => (string)($set['source'] ?? ''),
                'effective_from' => (string)($set['effective_from'] ?? ''),
            ];
        }

        $commission = app()->make(StaffCommissionRepository::class);
        $limit = $commission->rateLimit(0);

        return array_merge([
            'enabled' => true,
            'reason' => '',
            'active_set' => $activeSet,
            'sets' => $sets,
            'segment' => [
                'platform' => round((float)($segments['ratios']['platform'] ?? 0), 2),
                'channel' => round((float)($segments['ratios']['channel'] ?? 0), 2),
                'limits' => [
                    'platform_min' => (float)($cfg['platform']['min'] ?? 10),
                    'platform_max' => (float)($cfg['platform']['max'] ?? 20),
                    'platform_default' => (float)($cfg['platform']['default'] ?? 20),
                    'channel_min' => (float)($cfg['channel']['min'] ?? 10),
                    'channel_max' => (float)($cfg['channel']['max'] ?? 60),
                    'channel_default' => (float)($cfg['channel']['default'] ?? 30),
                    'merchant_floor' => (float)($cfg['merchant_floor'] ?? 10),
                ],
            ],
            'channel_roles' => $channelRoles,
            'role_types' => $roleTypes,
            'staff_limit' => [
                'retention_rate' => round((float)($limit['retention_rate'] ?? 0), 2),
                'cap_rate' => round((float)($limit['cap_rate'] ?? 0), 2),
                'max_rate' => round((float)($limit['max_rate'] ?? 0), 2),
                'max_rate_per_staff' => round((float)($limit['max_rate_per_staff'] ?? 0), 2),
                'max_ratio_of_retention' => round((float)($limit['max_ratio_of_retention'] ?? 0), 4),
                'rule_name' => (string)($limit['rule_name'] ?? ''),
            ],
            'defaults' => [
                'order_amount' => 100.0,
                'cost_amount' => 60.0,
                'cost_module_amount' => 5.0,
                'order_cost_amount' => 0.0,
                'monthly_orders' => 0,
                'sample' => true,
                'note' => '示例值，可改；成本=SKU 成本，成本模块=配送/打包等，订单级成本=按单录入成本',
            ],
            'warnings' => array_values($warnings),
        ], $base);
    }

    // ================================================================ B2 · 试算

    /**
     * 分润规则试算（只读）：调用 V2 引擎 simulate()（与 calculate() 同一管线/同一 allocate()）；
     * 支持临时覆盖段比例/渠道角色比例/业务员比例（仅试算，不写库）；AI 只解释、不参与分配。
     */
    public function ruleSimulate(int $adminUid, array $raw, array $identity = []): array
    {
        if (!$this->ruleEnabled()) {
            return $this->disabled('rule');
        }
        $t0 = microtime(true);
        $norm = ProfitSimRules::normalizeRuleRequest($raw);
        if (empty($norm['ok'])) {
            throw new ValidateException((string)$norm['error']);
        }
        $facts = $norm['facts'];

        /** @var MeishidaProfitV2CalcRepository $engine */
        $engine = app()->make(MeishidaProfitV2CalcRepository::class);
        $v2Enabled = false;
        try {
            $v2Enabled = (bool)$engine->enabled();
        } catch (\Throwable $e) {
            $v2Enabled = false;
        }

        $order = [
            'order_id' => 0,
            'mer_id' => (int)$facts['mer_id'],
            'uid' => 0,
            'pay_price' => (float)$facts['order_amount'],
            'pay_postage' => 0,
        ];
        $overrides = [
            'settle_amount' => (float)$facts['order_amount'],
            'cost_amount' => (float)$facts['cost_amount'],
            'cost_module_amount' => (float)$facts['cost_module_amount'],
            'order_cost_amount' => (float)$facts['order_cost_amount'],
            'now' => date('Y-m-d H:i:s'),
        ];
        if ((int)$facts['staff_uid'] > 0) $overrides['staff_uid'] = (int)$facts['staff_uid'];
        if ($facts['staff_ratio_override'] !== null) $overrides['staff_ratio_override'] = (float)$facts['staff_ratio_override'];
        if (!empty($facts['segment_overrides'])) $overrides['segment_overrides'] = $facts['segment_overrides'];
        if (!empty($facts['channel_role_overrides'])) $overrides['channel_role_overrides'] = $facts['channel_role_overrides'];
        if (!empty($facts['subjects'])) $overrides['subjects'] = $facts['subjects'];

        $r = $engine->simulate($order, $overrides);
        $calc = $this->buildRuleCalc($r, $facts, $v2Enabled);
        $template = ProfitSimRules::ruleTemplate($calc, $facts);
        $payload = ProfitSimRules::buildRuleAiPayload($facts, $calc);
        $ai = $this->explain('rule', $adminUid, (int)$facts['mer_id'], $payload, $template, $facts, $calc);

        return [
            'enabled' => true,
            'reason' => '',
            'calc' => $calc,
            'ai' => $ai,
            'meta' => [
                'rule_version' => ProfitSimRules::RULE_VERSION,
                'prompt_version' => ProfitSimRules::PROMPT_VERSION,
                'template_version' => ProfitSimRules::TEMPLATE_VERSION,
                'latency_ms' => $this->elapsedMs($t0),
                'generated_at' => date('Y-m-d H:i:s'),
                'identity' => [
                    'role' => (string)($identity['role'] ?? ''),
                    'level' => (string)($identity['level'] ?? ''),
                ],
                'disclaimer' => self::DISCLAIMER_RULE,
                'no_write' => true,
            ],
        ];
    }

    /** 引擎 simulate() 结果 → 响应 calc（只整理字段，不重算金额） */
    private function buildRuleCalc(array $r, array $facts, bool $v2Enabled): array
    {
        $g = round((float)($r['profit_amount'] ?? 0), 2);
        $segment = (array)($r['segment'] ?? []);
        $ratios = (array)($segment['ratios'] ?? []);
        $items = [];
        $platform = 0.0;
        $channel = 0.0;
        $staff = 0.0;
        $merchant = 0.0;
        $staffUid = (int)($r['staff_uid'] ?? 0);
        $staffRatio = 0.0;
        $staffCapped = 0;
        $channelItems = [];
        foreach ((array)($r['items'] ?? []) as $it) {
            $row = [
                'segment' => (string)($it['segment'] ?? ''),
                'subject_type' => (string)($it['subject_type'] ?? ''),
                'subject_id' => (string)($it['subject_id'] ?? ''),
                'role_key' => (string)($it['role_key'] ?? ''),
                'role_name' => (string)($it['role_name'] ?? ''),
                'calc_type' => (string)($it['calc_type'] ?? ''),
                'value_base' => (string)($it['value_base'] ?? ''),
                'ratio' => round((float)($it['ratio'] ?? 0), 4),
                'base_amount' => round((float)($it['base_amount'] ?? 0), 2),
                'amount' => round((float)($it['amount'] ?? 0), 2),
                'rule_id' => (int)($it['rule_id'] ?? 0),
                'rule_scope' => (string)($it['rule_scope'] ?? ''),
                'rule_source' => (string)($it['rule_source'] ?? ''),
                'is_capped' => (int)($it['is_capped'] ?? 0),
            ];
            $items[] = $row;
            $amt = $row['amount'];
            if ($row['role_key'] === 'platform') $platform += $amt;
            if ($row['segment'] === 'channel') {
                $channel += $amt;
                $channelItems[] = $row;
            }
            if ($row['role_key'] === 'merchant_staff') {
                $staff += $amt;
                $staffUid = (int)$row['subject_id'];
                $staffRatio = $row['ratio'];
                $staffCapped = $row['is_capped'];
            }
            if ($row['role_key'] === 'merchant') $merchant += $amt;
        }
        $platform = round($platform, 2);
        $channel = round($channel, 2);
        $staff = round($staff, 2);
        $merchant = round($merchant, 2);
        $sum = round($platform + $channel + $staff + $merchant, 2);
        $closed = !empty($r['closed']) && abs($sum - $g) < 0.005;

        // 告警归一（引擎 warnings + 试算覆盖 + 开关提示）
        $warnings = [];
        $seen = [];
        $rawWarnings = (array)($r['warnings'] ?? []);
        if (!$v2Enabled) {
            $rawWarnings[] = ['type' => 'v2_switch_off',
                'message' => '当前分润 V2 引擎未启用（msd_profit_v2_enabled=0）：本次为规则集/引擎试算预演，不代表现行结算口径'];
        }
        $hasClamp = false;
        $hasOverflow = false;
        $hasFloorGuard = false;
        foreach ($rawWarnings as $w) {
            $code = (string)($w['type'] ?? ($w['code'] ?? 'warning'));
            $msg = (string)($w['message'] ?? '');
            if ($msg === '') continue;
            if (isset($seen[$code . '|' . $msg])) continue;
            $seen[$code . '|' . $msg] = true;
            if ($code === 'segment_clamped') $hasClamp = true;
            if ($code === 'segment_overflow') $hasOverflow = true;
            if ($code === 'merchant_floor_guard') $hasFloorGuard = true;
            $level = 'warn';
            if (in_array($code, ['v2_switch_off', 'no_rule_set'], true) || strpos($code, 'sim_') === 0) $level = 'info';
            if (in_array($code, ['negative_profit', 'cost_missing', 'snapshot_not_closed'], true)) $level = 'error';
            $warnings[] = ['code' => $code, 'level' => $level, 'message' => $msg,
                'scope' => (string)($w['scope'] ?? ($w['segment'] ?? ''))];
        }

        // 业务员封顶/保底检测（引擎上限/保底在 allocate 内生效；此处只做「应发 vs 实发」提示）
        $staffWant = null;
        if ($staffRatio > 0 && $g > 0) {
            $staffWant = round($g * $staffRatio / 100, 2);
            if ($staff + 0.005 < $staffWant) {
                $warnings[] = ['code' => 'staff_cap_applied', 'level' => 'warn',
                    'message' => '业务员提成应发 ¥' . ProfitSimRules::fmtMoney($staffWant) . ' → 实发 ¥' . ProfitSimRules::fmtMoney($staff)
                        . '（受提成率上限/商户保底 ' . ProfitSimRules::fmtNum($this->engineFloor($r)) . '% 约束）', 'scope' => 'staff'];
            }
        }
        $sim = (array)($r['sim_overrides'] ?? []);

        // 校验清单
        $cfg = ['platform_min' => 10, 'platform_max' => 20, 'channel_min' => 10, 'channel_max' => 60, 'merchant_floor' => 10];
        $checks = [];
        $checks[] = ['code' => 'closed', 'label' => '合计闭合', 'ok' => $closed,
            'message' => '平台 ¥' . ProfitSimRules::fmtMoney($platform) . ' + 渠道 ¥' . ProfitSimRules::fmtMoney($channel)
                . ' + 业务员 ¥' . ProfitSimRules::fmtMoney($staff) . ' + 商户留存 ¥' . ProfitSimRules::fmtMoney($merchant)
                . ' = ¥' . ProfitSimRules::fmtMoney($sum) . '；毛利 G = ¥' . ProfitSimRules::fmtMoney($g)
                . ($closed ? ' → 闭合' : ' → 未闭合（异常，禁止采用）')];
        $checks[] = ['code' => 'segment_clamp', 'label' => '平台/渠道段钳制', 'ok' => !$hasClamp,
            'message' => '平台段 ' . ProfitSimRules::fmtNum($ratios['platform'] ?? 0) . '%（区间 10–20%）、渠道段 '
                . ProfitSimRules::fmtNum($ratios['channel'] ?? 0) . '%（区间 10–60%）'
                . ($hasClamp ? ' → 已触发钳制，请核对覆盖值' : ' → 在区间内')];
        $checks[] = ['code' => 'merchant_floor', 'label' => '品牌保底 10%', 'ok' => !$hasFloorGuard && !$hasOverflow,
            'message' => '平台段+渠道段 ≤ 100% − 品牌保底 10%；业务员提成不得击穿品牌保底'
                . (($hasFloorGuard || $hasOverflow) ? ' → 已触发保底/压缩告警' : ' → 未触发')];
        $checks[] = ['code' => 'total_le_100', 'label' => '合计比例 ≤ 100%', 'ok' => ((float)($ratios['platform'] ?? 0) + (float)($ratios['channel'] ?? 0)) <= 90.0001,
            'message' => '平台段 ' . ProfitSimRules::fmtNum($ratios['platform'] ?? 0) . '% + 渠道段 '
                . ProfitSimRules::fmtNum($ratios['channel'] ?? 0) . '% = '
                . ProfitSimRules::fmtNum((float)($ratios['platform'] ?? 0) + (float)($ratios['channel'] ?? 0)) . '%（≤ 90%，商户保底 10%）'];
        $commission = app()->make(StaffCommissionRepository::class);
        $limit = $commission->rateLimit((int)$facts['mer_id']);
        $staffOk = true;
        $staffMsg = '未指定业务员：业务员提成 ¥0';
        if ($staffRatio > 0) {
            $staffOk = ($staffRatio <= (float)($limit['max_rate'] ?? 0) + 0.0001);
            $staffMsg = '业务员比例 ' . ProfitSimRules::fmtNum($staffRatio) . '%（本店可设上限 '
                . ProfitSimRules::fmtNum($limit['max_rate'] ?? 0) . '% = 留存率 ' . ProfitSimRules::fmtNum($limit['retention_rate'] ?? 0)
                . '% × ' . ProfitSimRules::fmtNum(($limit['max_ratio_of_retention'] ?? 0.5) * 100) . '%）'
                . ($staffOk ? ' → 符合' : ' → 超出可设上限（保存会被拒绝），引擎按上限计');
        }
        $checks[] = ['code' => 'staff_rate', 'label' => '业务员比例上限', 'ok' => $staffOk, 'message' => $staffMsg];

        // 月度
        $orders = max(0, (int)($facts['monthly_orders'] ?? 0));
        $monthly = [
            'orders' => $orders,
            'gross' => $orders > 0 ? round($g * $orders, 2) : null,
            'platform' => $orders > 0 ? round($platform * $orders, 2) : null,
            'channel' => $orders > 0 ? round($channel * $orders, 2) : null,
            'staff' => $orders > 0 ? round($staff * $orders, 2) : null,
            'merchant_retain' => $orders > 0 ? round($merchant * $orders, 2) : null,
        ];

        $ruleSet = (array)($r['rule_set'] ?? []);
        $effectiveOverrides = [
            'applied' => $sim,
            'requested' => [
                'segment' => (array)($facts['segment_overrides'] ?? []),
                'channel_role' => (array)($facts['channel_role_overrides'] ?? []),
                'staff_ratio' => $facts['staff_ratio_override'],
            ],
            'effective' => [
                'platform_ratio' => round((float)($ratios['platform'] ?? 0), 2),
                'channel_ratio' => round((float)($ratios['channel'] ?? 0), 2),
                'staff_ratio' => round($staffRatio, 2),
            ],
        ];

        return [
            'base' => [
                'order_amount' => round((float)($r['settle_amount'] ?? 0), 2),
                'cost_amount' => round((float)($r['cost_amount'] ?? 0), 2),
                'cost_module_amount' => round((float)($r['cost_module_amount'] ?? 0), 2),
                'order_cost_amount' => round((float)($r['order_cost_amount'] ?? 0), 2),
                'gross_profit' => $g,
                'gross_profit_cents' => (int)($r['profit_cents'] ?? 0),
            ],
            'rule_set' => [
                'set_id' => (int)($ruleSet['set_id'] ?? 0),
                'set_name' => (string)($ruleSet['set_name'] ?? '内置兜底（平台 20 / 渠道 0）'),
                'version' => (int)($ruleSet['version'] ?? 0),
                'source' => (string)($ruleSet['source'] ?? 'builtin'),
                'scope_type' => (string)($ruleSet['scope_type'] ?? ''),
                'scope_id' => (int)($ruleSet['scope_id'] ?? 0),
            ],
            'segments' => [
                'platform_ratio' => round((float)($ratios['platform'] ?? 0), 2),
                'channel_ratio' => round((float)($ratios['channel'] ?? 0), 2),
                'merchant_gross' => round((float)($segment['merchant_gross'] ?? 0), 2),
                'channel_budget' => round((float)($segment['channel_budget'] ?? 0), 2),
                'channel_actual' => round((float)($segment['channel_actual'] ?? 0), 2),
                'leftover' => round((float)($segment['leftover'] ?? 0), 2),
            ],
            'items' => $items,
            'channel_items' => $channelItems,
            'platform' => ['amount' => $platform],
            'channel' => [
                'budget' => round((float)($segment['channel_budget'] ?? 0), 2),
                'actual' => $channel,
                'leftover' => round((float)($segment['leftover'] ?? 0), 2),
                'items' => $channelItems,
            ],
            'staff' => [
                'uid' => $staffUid,
                'ratio' => round($staffRatio, 2),
                'amount' => $staff,
                'want_amount' => $staffWant,
                'is_capped' => $staffCapped,
                'simulated' => ($staffUid === MeishidaProfitV2CalcRepository::SIM_STAFF_UID),
            ],
            'merchant' => [
                'gross' => round((float)($segment['merchant_gross'] ?? 0), 2),
                'staff' => round((float)($segment['merchant_staff'] ?? 0), 2),
                'retain' => $merchant,
            ],
            'totals' => [
                'platform' => $platform,
                'channel' => $channel,
                'staff' => $staff,
                'merchant_retain' => $merchant,
                'sum' => $sum,
                'gross_profit' => $g,
                'leftover' => round((float)($segment['leftover'] ?? 0), 2),
                'closed' => $closed,
            ],
            'monthly' => $monthly,
            'checks' => $checks,
            'warnings' => $warnings,
            'skips' => array_values((array)($r['skips'] ?? [])),
            'unattributed' => array_values((array)($r['unattributed'] ?? [])),
            'overrides' => $effectiveOverrides,
            'engine' => [
                'name' => 'v2',
                'calc_version' => (string)($r['calc_version'] ?? 'v2'),
                'v2_enabled' => $v2Enabled,
                'engine_mode' => $this->engineMode(),
                'channel_tree_read' => $this->channelTreeRead(),
                'note' => $v2Enabled ? 'V2 引擎已启用，试算与其同源' : 'V2 引擎未启用：本次为规则集/引擎预演，不代表现行结算（现行结算以旧链路为准）',
            ],
        ];
    }

    /**
     * 本店提成上限（试算口径，与 MerchantStaffProfitRepository::save() 对齐）：
     *   save() 校验合计时用「Σ 其他业务员(status=1 且 staff_uid<>本人)」；选定了业务员时，
     *   已分配/剩余可分配均排除本人当前比例（改自己的比例不应把自己算成占用）；未选定时按全店已分配。
     * @param array $limit StaffCommissionRepository::rateLimit() 结果（含全店 allocated）
     * @return array 调整 allocated/remaining 后的 limit（保留 allocated_total=全店已分配）
     */
    private function staffLimitForSim(int $merId, array $limit, int $staffUid): array
    {
        $allocatedTotal = round((float)($limit['allocated'] ?? 0), 2);
        $allocated = $allocatedTotal;
        if ($staffUid > 0) {
            try {
                $allocated = round((float)Db::name('meishida_merchant_staff_profit')
                    ->where('mer_id', $merId)->where('status', 1)
                    ->where('staff_uid', '<>', $staffUid)->sum('ratio'), 2);
            } catch (\Throwable $e) {
                $allocated = $allocatedTotal;
            }
        }
        $capRate = (float)($limit['cap_rate'] ?? 0);
        $limit['allocated_total'] = $allocatedTotal;
        $limit['allocated'] = $allocated;
        $limit['remaining'] = round(max(0.0, $capRate - $allocated), 4);
        return $limit;
    }

    /** 读取引擎结果中的商户保底比例（仅提示文案用；缺省 10） */
    private function engineFloor(array $r): float
    {
        $floor = $r['rule_snapshot']['segments_floor']['merchant'] ?? null;
        if ($floor === null) {
            $cfg = (array)($r['config'] ?? []);
            $floor = $cfg['merchant_floor'] ?? 10;
        }
        return (float)$floor;
    }

    // ================================================================ AI 解释（只解释，失败模板回退）

    /**
     * @return array{available:bool,text:string,source:string,model:string,cached:bool,fallback_reason:string}
     */
    private function explain(string $kind, int $uid, int $merId, array $payload, string $template, array $facts, array $calc): array
    {
        $aiText = $template;
        $aiSource = 'template';
        $aiModel = '';
        $aiCached = false;
        $fallback = '';
        $attempted = false;
        $tokensIn = 0;
        $tokensOut = 0;

        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $digest = md5((string)$payloadJson);

        if (!$this->modelEnabled()) {
            $fallback = 'model_off';
        } elseif (!is_string($payloadJson) || $payloadJson === '' || ProfitSimRules::scanPii($payloadJson)) {
            $fallback = 'payload_unsafe';
        } else {
            $cacheKey = 'msd:profit_sim:ai:' . $kind . ':' . $digest;
            $hit = $this->cacheGet($cacheKey);
            if (is_array($hit) && isset($hit['text']) && (string)$hit['text'] !== '') {
                $aiText = (string)$hit['text'];
                $aiSource = 'ai';
                $aiModel = (string)($hit['model'] ?? $this->model->model());
                $aiCached = true;
            } else {
                $rl = $this->rateLimit($kind, $uid);
                if ($rl !== '') {
                    $fallback = $rl;
                } elseif (!$this->model->configured()) {
                    $fallback = 'no_key';
                } else {
                    $budget = $this->budgetInfo();
                    if (!empty($budget['exhausted'])) {
                        $fallback = 'budget_exhausted';
                    } else {
                        $system = $kind === 'rule' ? ProfitSimRules::ruleSystemPrompt() : ProfitSimRules::staffSystemPrompt();
                        $messages = [
                            ['role' => 'system', 'content' => $system],
                            ['role' => 'user', 'content' => $payloadJson],
                        ];
                        $attempted = true;
                        try {
                            $res = $this->model->chat($messages);
                        } catch (\Throwable $e) {
                            $res = ['ok' => false, 'fallback_reason' => 'model_error', 'tokens_in' => 0, 'tokens_out' => 0, 'content' => ''];
                        }
                        $tokensIn = (int)($res['tokens_in'] ?? 0);
                        $tokensOut = (int)($res['tokens_out'] ?? 0);
                        if (!empty($res['ok'])) {
                            $valid = $kind === 'rule'
                                ? ProfitSimRules::validateRuleAiOutput((string)($res['content'] ?? ''), $payload)
                                : ProfitSimRules::validateStaffAiOutput((string)($res['content'] ?? ''), $payload);
                            if (!empty($valid['ok'])) {
                                $aiText = (string)$valid['text'];
                                $aiSource = 'ai';
                                $aiModel = $this->model->model();
                                $this->cacheSet($cacheKey, ['text' => $aiText, 'model' => $aiModel]);
                            } else {
                                $fallback = (string)($valid['reason'] ?? 'model_invalid_output');
                            }
                        } else {
                            $fallback = (string)($res['fallback_reason'] ?? 'model_error');
                        }
                    }
                }
            }
        }
        if ($aiSource !== 'ai') $aiText = $template;
        $ai = [
            'available' => true,
            'text' => $aiText,
            'source' => $aiSource,
            'model' => $aiSource === 'ai' ? $aiModel : '',
            'cached' => $aiCached,
            'fallback_reason' => $aiSource === 'ai' ? '' : $fallback,
        ];

        // 审计日志（复用 eb_meishida_ai_prod_log；只存摘要，不存 AI 文案/原始输入/PII；失败不影响响应）
        $this->writeLog($kind, $uid, $merId, $facts, $calc, $digest, [
            'source' => $aiSource,
            'degraded' => $aiSource !== 'ai',
            'fallback_reason' => $aiSource === 'ai' ? '' : $fallback,
            'is_cached' => $aiCached ? 1 : 0,
            'provider' => $attempted ? $this->model->provider() : '',
            'model' => $attempted ? $this->model->model() : ($aiCached ? $aiModel : ''),
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'text_len' => mb_strlen($aiText),
        ]);

        return $ai;
    }

    private function writeLog(string $kind, int $uid, int $merId, array $facts, array $calc, string $digest, array $opts): void
    {
        try {
            $tokensIn = (int)($opts['tokens_in'] ?? 0);
            $tokensOut = (int)($opts['tokens_out'] ?? 0);
            $task = $kind === 'rule' ? self::TASK_RULE : self::TASK_STAFF;
            $base = (array)($calc['base'] ?? []);
            $warnings = (array)($calc['warnings'] ?? []);
            $result = [
                'ai' => [
                    'source' => (string)($opts['source'] ?? 'template'),
                    'cached' => !empty($opts['is_cached']),
                    'fallback_reason' => (string)($opts['fallback_reason'] ?? ''),
                    'text_len' => (int)($opts['text_len'] ?? 0),
                ],
                'gross_profit' => (float)($base['gross_profit'] ?? 0),
                'warnings_count' => count($warnings),
                'warning_codes' => array_values(array_map(function ($w) {
                    return (string)($w['code'] ?? ($w['type'] ?? ''));
                }, $warnings)),
            ];
            if ($kind === 'staff') {
                $inputMeta = [
                    'kind' => 'staff',
                    'order_amount' => (float)($base['order_amount'] ?? 0),
                    'cost_amount' => (float)($base['cost_amount'] ?? 0),
                    'cost_module_amount' => (float)($base['cost_module_amount'] ?? 0),
                    'ratio_input' => (float)($calc['ratio']['input'] ?? 0),
                    'ratio_effective' => (float)($calc['ratio']['effective'] ?? 0),
                    'capped' => !empty($calc['ratio']['capped']) ? 1 : 0,
                    'monthly_orders' => (int)($calc['monthly']['orders'] ?? 0),
                ];
                $result['staff'] = [
                    'amount' => (float)($calc['staff']['amount'] ?? 0),
                    'order_cap_hit' => !empty($calc['staff']['order_cap_hit']),
                    'merchant_retain' => (float)($calc['merchant']['retention_after_staff'] ?? 0),
                    'total_ratio' => (float)($calc['total']['total_ratio'] ?? 0),
                    'cap_rate' => (float)($calc['limits']['cap_rate'] ?? 0),
                    'max_rate' => (float)($calc['limits']['max_rate'] ?? 0),
                ];
            } else {
                $inputMeta = [
                    'kind' => 'rule',
                    'mer_id' => (int)($facts['mer_id'] ?? 0),
                    'order_amount' => (float)($base['order_amount'] ?? 0),
                    'cost_amount' => (float)($base['cost_amount'] ?? 0),
                    'cost_module_amount' => (float)($base['cost_module_amount'] ?? 0),
                    'order_cost_amount' => (float)($base['order_cost_amount'] ?? 0),
                    'platform_ratio' => (float)($calc['segments']['platform_ratio'] ?? 0),
                    'channel_ratio' => (float)($calc['segments']['channel_ratio'] ?? 0),
                    'staff_ratio' => (float)($calc['staff']['ratio'] ?? 0),
                    'monthly_orders' => (int)($calc['monthly']['orders'] ?? 0),
                    'has_overrides' => (!empty($calc['overrides']['applied'])) ? 1 : 0,
                    'v2_enabled' => !empty($calc['engine']['v2_enabled']) ? 1 : 0,
                ];
                $result['totals'] = [
                    'platform' => (float)($calc['totals']['platform'] ?? 0),
                    'channel' => (float)($calc['totals']['channel'] ?? 0),
                    'staff' => (float)($calc['totals']['staff'] ?? 0),
                    'merchant_retain' => (float)($calc['totals']['merchant_retain'] ?? 0),
                    'sum' => (float)($calc['totals']['sum'] ?? 0),
                    'closed' => !empty($calc['totals']['closed']),
                ];
            }
            $row = [
                'task' => $task,
                'uid' => max(0, $uid),
                'mer_id' => max(0, $merId),
                'provider' => (string)($opts['provider'] ?? ''),
                'model' => (string)($opts['model'] ?? ''),
                'prompt_version' => ProfitSimRules::PROMPT_VERSION,
                'rule_version' => ProfitSimRules::RULE_VERSION,
                'source' => (string)($opts['source'] ?? 'template'),
                'degraded' => !empty($opts['degraded']) ? 1 : 0,
                'fallback_reason' => (string)($opts['fallback_reason'] ?? ''),
                'is_cached' => !empty($opts['is_cached']) ? 1 : 0,
                'latency_ms' => 0,
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'cost_est' => $this->costEst($tokensIn, $tokensOut),
                'input_digest' => $digest,
                'input_meta' => $inputMeta,
                'result_json' => $result,
                'warnings_count' => count($warnings),
                'create_time' => date('Y-m-d H:i:s'),
            ];
            $this->logRepo->create($row);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_profit_sim] 日志写入失败：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
