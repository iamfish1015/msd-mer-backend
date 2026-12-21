<?php
// +----------------------------------------------------------------------
// | 每食达 · PC 商品价格设置 AI 填价助手（1.0.269）· 服务编排
// | 入口（PC 商户后台，商家 token；前缀 /mer）：
// |   GET  /mer/meishida/ai/pc-price-assist/config   开关/口径/限额/预算（不查参考、不调模型、不写日志）
// |   POST /mer/meishida/ai/pc-price-assist          站内同品类参考区间 + AI/模板说明
// | 硬边界：
// |   - 只返回「站内同品类参考区间 + AI/模板说明」；不重算/不改建议价；不写商品/价格/审核/业务表；
// |   - 开关 msd_ai_pc_price_assist_enabled 默认 '0'（独立于 268 小程序开关 msd_ai_price_assist_enabled）；
// |     关闭 → HTTP 200 enabled=false，不查参考/不调模型/不写日志/不占限流；
// |   - 参考统计复用 268 AiPriceAssistService::fetchReference（eb_product_tier_price + 平台同品类非删除商品（含已隐藏/未上架）+ 1 件 +
// |     restaurant 基准；1.0.269 整件参考：排除半件 SKU 与 <¥1 测试/脏价；样本≥20、不足放宽一级类目、仍不足 available=false）；
// |     PC 商品类目取 eb_store_product.cate_code；268 与 PC 共用 fetchReference，口径/文案天然同源；
// |   - AI 复用现有 AiAssistModelClient（AIOKK/DeepSeek；超时/重试/降级/usage）；失败 → 规则模板（source=template）；
// |   - 日志复用 eb_meishida_ai_prod_log（task=pc_price_assist；只写摘要，不存 AI 文案/原始输入/PII/商品名）；
// |   - 日预算/单价复用 W3 键（msd_ai_product_publish_budget/_price_in/_price_out）；限流独立 Redis 键（按商户）；
// |   - 分润后所得：不展示/不计算数字（以「利润分成」页为准）；低于成本项仅提示，不自动通过。
// | 版本：RULE pc-price-1.0 / PROMPT pc-price-assist-v1 / TEMPLATE pc-price-tpl-20261215-v1
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\AiProductLogRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class AiPcPriceAssistService
{
    // 配置键（eb_system_config_value.config_key varchar(32)；enabled=30、model=28，均 ≤32）
    const CONFIG_ENABLED = 'msd_ai_pc_price_assist_enabled';
    const CONFIG_MODEL = 'msd_ai_pc_price_assist_model';
    // 预算/单价复用 W3 现有键（与 268/W3 共用日预算，保守不超支）
    const CONFIG_BUDGET = 'msd_ai_product_publish_budget';
    const CONFIG_PRICE_IN = 'msd_ai_product_publish_price_in';
    const CONFIG_PRICE_OUT = 'msd_ai_product_publish_price_out';

    /** 限流（固定窗口，按商户）：10/分、60/日；仅 AI 模型调用前检查，参考统计不受限 */
    const LIMITS = [
        'merchant' => ['min' => 10, 'day' => 60],
    ];

    /** AI 成功结果缓存（按商户隔离；命中不耗 token、不占限流/预算；仅缓存 AI 文案，不缓存参考） */
    const CACHE_TTL = 300;
    const MAX_TOKENS = 800;
    const MAX_PAYLOAD_BYTES = 65536;
    const MODEL_TIMEOUT = 5;
    const MODEL_CONNECT_TIMEOUT = 2;
    const MODEL_TEMPERATURE = 0.2;

    const TASK = 'pc_price_assist';
    /** PC 参考基准：餐饮门店（对外统一销售价/档位一）1 件档 */
    const REFERENCE_CUSTOMER_TYPE = 'restaurant';

    /** @var AiAssistModelClient */
    private $model;
    /** @var AiProductLogRepository */
    private $logRepo;
    /** @var AiPriceAssistService|null */
    private $priceAssist;
    /** @var callable|null 参考统计注入（单测/演练用；生产不注入） */
    private $referenceFetcher;

    public function __construct()
    {
        $this->model = new AiAssistModelClient(self::modelConfig());
        $this->logRepo = new AiProductLogRepository();
        $this->priceAssist = null;
    }

    public function setModelClient(AiAssistModelClient $client): void
    {
        $this->model = $client;
    }

    public function setLogRepository(AiProductLogRepository $repo): void
    {
        $this->logRepo = $repo;
    }

    public function setPriceAssistService(?AiPriceAssistService $svc): void
    {
        $this->priceAssist = $svc;
    }

    public function setReferenceFetcher(callable $fn): void
    {
        $this->referenceFetcher = $fn;
    }

    public function modelClient(): AiAssistModelClient
    {
        return $this->model;
    }

    /** 复用 268 AI 客户端；覆盖输出规模/温度/超时 */
    public static function modelConfig(): array
    {
        return array_merge(AiAssistModelClient::defaultConfig(), [
            'max_tokens' => self::MAX_TOKENS,
            'temperature' => self::MODEL_TEMPERATURE,
            'timeout' => self::MODEL_TIMEOUT,
            'connect_timeout' => self::MODEL_CONNECT_TIMEOUT,
        ]);
    }

    // ================================================================ 配置 / 开关 / 权限

    public function enabled(): bool
    {
        try {
            return (string)systemConfigNoCache(self::CONFIG_ENABLED) === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function modelEnabled(): bool
    {
        try {
            $v = (string)systemConfigNoCache(self::CONFIG_MODEL);
            return $v === '' ? true : $v === '1';
        } catch (\Throwable $e) {
            return true;
        }
    }

    private function cfg(string $key, string $default = ''): string
    {
        try {
            $v = (string)systemConfigNoCache($key);
            return $v === '' ? $default : $v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * 访问判定：PC 独立总开关 + 商户身份（merId>0；由 MerchantTokenMiddleware 保证登录）。
     * @return array{ok:bool,reason:string,mer_id:int,switch_on:bool}
     */
    public function access(int $merId): array
    {
        $switchOn = $this->enabled();
        $ok = $switchOn && $merId > 0;
        $reason = $ok ? '' : (!$switchOn ? 'switch_off' : 'not_merchant');
        return ['ok' => $ok, 'reason' => $reason, 'mer_id' => $merId, 'switch_on' => $switchOn];
    }

    /** 日预算信息（读 AI 日志表；与 W3/268 共用日预算键与当日成本合计） */
    public function budgetInfo(): array
    {
        $daily = (float)$this->cfg(self::CONFIG_BUDGET, '100');
        $used = 0.0;
        try {
            $used = $this->logRepo->todayCostEst(date('Y-m-d 00:00:00'));
        } catch (\Throwable $e) {
            $used = 0.0;
        }
        $used = round(max(0.0, $used), 4);
        $remaining = round(max(0.0, $daily - $used), 4);
        return [
            'daily_cny' => $daily,
            'used_cny' => $used,
            'remaining_cny' => $remaining,
            'exhausted' => ($daily <= 0 || $used >= $daily),
        ];
    }

    /** 配置（不查参考、不调模型、不写日志、不占限流；前端据此隐藏入口/带出默认参数） */
    public function config(int $merId): array
    {
        $access = $this->access($merId);
        $budget = $this->budgetInfo();
        return [
            'enabled' => (bool)$access['ok'],
            'pc_price_assist_enabled' => (bool)$access['ok'],
            'reason' => (string)$access['reason'],
            'switch_on' => (bool)$access['switch_on'],
            'model_enabled' => $this->modelEnabled(),
            'channel' => 'pc_product_pricing',
            'business_model' => 'PC 两档（最低销售价 + 第二档按点数/金额）+ 买家分组专属价；非小程序四类客户×3档',
            'sample_min' => AiPriceAssistRules::SAMPLE_MIN,
            'limits' => [
                'merchant' => self::LIMITS['merchant'],
                'cache_ttl' => self::CACHE_TTL,
            ],
            'defaults' => [
                'target_margin' => AiPcPriceAssistRules::TARGET_MARGIN_DEFAULT,
                'target_margin_slider' => [0.10, 0.40],
                'target_margin_input' => [AiPcPriceAssistRules::TARGET_MARGIN_MIN, AiPcPriceAssistRules::TARGET_MARGIN_MAX],
                'tier2' => ['mode' => 1, 'points' => -3.0, 'amount' => -5.0],
                'near_cost_margin_pct' => AiPcPriceAssistRules::NEAR_COST_MARGIN_PCT,
            ],
            'reference' => [
                'source' => 'eb_product_tier_price（站内同品类整件挂价，含已隐藏/未上架；餐饮门店 1 件档；排除半件SKU与<¥1测试价）',
                'customer_type' => self::REFERENCE_CUSTOMER_TYPE,
                'sample_min' => AiPriceAssistRules::SAMPLE_MIN,
                'min_qty' => AiPriceAssistRules::MIN_QTY_BASIS,
                'level_fallback' => 'tier1',
                'outlier_rule' => 'price>=1 & 整件SKU(排除半件) & mean±3σ',
                'quantile' => 'linear(R-7)',
                'cate_source' => 'eb_store_product.cate_code（v3 二级码；为空→无参考）',
            ],
            'redline' => ['kind' => 'cost', 'note' => 'PC 红线 = 成本价（不使用小程序 85% 售价红线）'],
            'profit_policy' => AiPcPriceAssistRules::NOTE_PROFIT_POLICY,
            'budget' => $budget,
            'rule_version' => AiPcPriceAssistRules::RULE_VERSION,
            'prompt_version' => AiPcPriceAssistRules::PROMPT_VERSION,
            'template_version' => AiPcPriceAssistRules::TEMPLATE_VERSION,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ================================================================ 入口

    /**
     * 参考 + AI 说明（开关关闭/非商户/降级均不抛异常；仅参数非法抛 ValidateException → 控制器 400）。
     * @return array 或 ['__deny'=>'not_merchant']
     */
    public function assist(int $merId, int $adminId, array $raw): array
    {
        if (!$this->enabled()) {
            return $this->disabledResponse('switch_off');
        }
        if ($merId <= 0) {
            return ['__deny' => 'not_merchant'];
        }

        $t0 = microtime(true);
        $this->guardPayload($raw);
        $norm = AiPcPriceAssistRules::normalizeRequest($raw);
        if (empty($norm['ok'])) {
            throw new ValidateException((string)$norm['error']);
        }
        $facts = $norm['facts'];
        $meta = $norm['meta'];

        // 参考区间（站内只读；本功能不写业务表）
        $cateCode = (string)$facts['cate_code'];
        if ($cateCode === '' && (int)$facts['product_id'] > 0) {
            $cateCode = $this->productCateCode((int)$facts['product_id']);
            $facts['cate_code'] = $cateCode;
        }
        try {
            $reference = $this->fetchReference($cateCode, (int)$facts['product_id']);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_pc_price] reference 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            $reference = AiPriceAssistRules::emptyReference(self::REFERENCE_CUSTOMER_TYPE);
            $reference['cate_code'] = $cateCode;
        }

        // 参考模式两阶段：skip_ai=true 时只返回站内参考（不调模型/不占限流/不写日志），
        // 供前端先拿参考中位价算建议价，再带完整 suggestions 请求 AI 说明（避免参考模式下两次数值不一致）。
        if (!empty($raw['skip_ai'])) {
            return $this->referenceOnlyResponse($reference, $facts, $meta);
        }

        // 派生量 + 规则模板（只解释，不重算价）
        $analysis = AiPcPriceAssistRules::analyze($facts);
        $template = AiPcPriceAssistRules::template($facts, $reference, $analysis);
        $warnings = AiPcPriceAssistRules::warnings($facts, $reference, $analysis);
        $digest = $this->digest($facts, $reference, $analysis);

        // AI 说明（可降级；不抛异常）
        $aiText = $template;
        $aiSource = 'template';
        $aiModel = '';
        $aiCached = false;
        $fallback = '';
        $attempted = false;
        $tokensIn = 0;
        $tokensOut = 0;

        if (!$this->modelEnabled()) {
            $fallback = 'model_off';
        } else {
            $cacheKey = self::cacheKey($merId, $digest);
            $hit = $this->cacheGet($cacheKey);
            if (is_array($hit) && isset($hit['text']) && (string)$hit['text'] !== '') {
                $aiText = (string)$hit['text'];
                $aiSource = 'ai';
                $aiModel = (string)($hit['model'] ?? $this->model->model());
                $aiCached = true;
            } else {
                $rl = $this->rateLimit($merId);
                if ($rl !== '') {
                    $fallback = $rl;
                } elseif (!$this->model->configured()) {
                    $fallback = 'no_key';
                } else {
                    $budget = $this->budgetCheck();
                    if ($budget !== '') {
                        $fallback = $budget;
                    } else {
                        $payload = AiPcPriceAssistRules::buildAiPayload($facts, $reference, $analysis);
                        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        if (!is_string($payloadJson) || $payloadJson === '' || AiPriceAssistRules::scanPii($payloadJson)) {
                            $fallback = 'payload_unsafe';
                        } else {
                            $messages = [
                                ['role' => 'system', 'content' => AiPcPriceAssistRules::systemPrompt()],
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
                                $valid = AiPcPriceAssistRules::validateModelOutput((string)($res['content'] ?? ''), $facts, $reference, $analysis);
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
        }
        if ($aiSource !== 'ai') {
            $aiText = $template;
        }
        $degraded = ($aiSource !== 'ai');

        $latency = $this->elapsedMs($t0);
        $provider = $attempted ? $this->model->provider() : '';
        $modelUsed = $attempted ? $this->model->model() : ($aiCached ? $aiModel : '');

        $resp = [
            'enabled' => true,
            'channel' => 'pc_product_pricing',
            'reference' => $reference,
            'ai' => [
                'available' => true,
                'text' => $aiText,
                'source' => $aiSource,
                'model' => $aiSource === 'ai' ? $aiModel : '',
                'cached' => $aiCached,
                'fallback_reason' => $aiSource === 'ai' ? '' : $fallback,
            ],
            'meta' => [
                'rule_version' => AiPcPriceAssistRules::RULE_VERSION,
                'prompt_version' => AiPcPriceAssistRules::PROMPT_VERSION,
                'template_version' => AiPcPriceAssistRules::TEMPLATE_VERSION,
                'latency_ms' => $latency,
                'suggestions_count' => (int)$meta['suggestions_count'],
                'suggestions_sent' => (int)$meta['suggestions_sent'],
                'group_count' => (int)$meta['group_count'],
                'redline_kind' => 'cost',
                'profit_policy' => AiPcPriceAssistRules::NOTE_PROFIT_POLICY,
                'generated_at' => date('Y-m-d H:i:s'),
            ],
        ];

        // 审计日志（复用 eb_meishida_ai_prod_log，task=pc_price_assist；不存原文/PII/AI 文案；失败不影响响应）
        $this->writeLog($adminId, $merId, $facts, $reference, $analysis, $warnings, $digest, [
            'source' => $aiSource,
            'degraded' => $degraded,
            'fallback_reason' => $aiSource === 'ai' ? '' : $fallback,
            'is_cached' => $aiCached ? 1 : 0,
            'provider' => $provider,
            'model' => $modelUsed,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'latency_ms' => $latency,
            'text_len' => mb_strlen($aiText),
        ]);

        return $resp;
    }

    // ================================================================ 参考区间（复用 268）

    /**
     * 参考统计：复用 268 AiPriceAssistService::fetchReference（eb_product_tier_price + 平台同品类非删除商品（含已隐藏/未上架）+ 1 件 +
     * restaurant 基准；样本≥20 / 一级类目放宽 / 不足 available=false）。PC 商品类目取 eb_store_product.cate_code。
     */
    public function fetchReference(string $cateCode, int $productId = 0): array
    {
        if ($this->referenceFetcher !== null) {
            $r = call_user_func($this->referenceFetcher, $cateCode, $productId);
            return is_array($r) ? $r : AiPriceAssistRules::emptyReference(self::REFERENCE_CUSTOMER_TYPE);
        }
        if ($this->priceAssist === null) {
            $this->priceAssist = new AiPriceAssistService();
        }
        return $this->priceAssist->fetchReference($cateCode, self::REFERENCE_CUSTOMER_TYPE, $productId);
    }

    /** 商品类目（仅当请求未带 cate_code 时按 product_id 只读回填；不返回商品信息） */
    private function productCateCode(int $productId): string
    {
        try {
            $c = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->value('cate_code');
            return trim((string)$c);
        } catch (\Throwable $e) {
            return '';
        }
    }

    // ================================================================ 限流 / 预算 / 缓存 / 工具

    public static function rateKeys(int $merId): array
    {
        $now = time();
        return [
            'min' => 'msd_ai_pc_price_rl_m' . $merId . '_' . intdiv($now, 60),
            'day' => 'msd_ai_pc_price_rl_d' . $merId . '_' . date('Ymd', $now),
            'ttl_day' => max(60, strtotime('tomorrow', $now) - $now),
        ];
    }

    /** 固定窗口限流：返回 '' 允许；否则 'rate_limited'（被拒绝不累加） */
    private function rateLimit(int $merId): string
    {
        $keys = self::rateKeys($merId);
        $cnt = function (string $k): int {
            try {
                return (int)Cache::get($k, 0);
            } catch (\Throwable $e) {
                return 0;
            }
        };
        $cMin = $cnt($keys['min']);
        $cDay = $cnt($keys['day']);
        if ($cMin >= (int)self::LIMITS['merchant']['min']) return 'rate_limited';
        if ($cDay >= (int)self::LIMITS['merchant']['day']) return 'rate_limited';
        try {
            Cache::set($keys['min'], $cMin + 1, 60);
            Cache::set($keys['day'], $cDay + 1, (int)$keys['ttl_day']);
        } catch (\Throwable $e) {
        }
        return '';
    }

    /** 日预算：'' 允许；'budget_exceeded' 熔断（复用 W3 预算键 + 当日 AI 日志 cost_est 合计；<=0 视为用尽） */
    private function budgetCheck(): string
    {
        $budget = (float)$this->cfg(self::CONFIG_BUDGET, '100');
        if ($budget <= 0) return 'budget_exceeded';
        $spent = 0.0;
        try {
            $spent = $this->logRepo->todayCostEst(date('Y-m-d 00:00:00'));
        } catch (\Throwable $e) {
            $spent = 0.0;
        }
        if ($spent >= $budget) return 'budget_exceeded';
        return '';
    }

    private function costEst(int $tokensIn, int $tokensOut): float
    {
        $pin = (float)$this->cfg(self::CONFIG_PRICE_IN, '2');
        $pout = (float)$this->cfg(self::CONFIG_PRICE_OUT, '8');
        return round($tokensIn / 1000000 * $pin + $tokensOut / 1000000 * $pout, 4);
    }

    public static function cacheKey(int $merId, string $digest): string
    {
        return 'msd_ai_pc_price_ai_m' . $merId . '_' . $digest;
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

    private function guardPayload(array $raw): void
    {
        $size = strlen((string)json_encode($raw, JSON_UNESCAPED_UNICODE));
        if ($size > self::MAX_PAYLOAD_BYTES) {
            throw new ValidateException(AiPcPriceAssistRules::MSG_TOO_LARGE);
        }
    }

    /** 输入摘要（不可逆）：用于缓存键与日志 input_digest；不含原文/商品名/PII */
    private function digest(array $facts, array $reference, array $analysis): string
    {
        $sugg = [];
        foreach ((array)$facts['suggestions'] as $s) {
            $sugg[] = [$s['key'], $s['price'], $s['margin_pct']];
        }
        $canon = [
            'ch' => 'pc',
            'mode' => (string)$facts['mode'],
            'cate' => (string)$facts['cate_code'],
            'cost' => (float)$facts['cost'],
            'tm' => (float)$facts['target_margin'],
            't2' => [(int)$facts['tier2']['mode'], (float)$facts['tier2']['value']],
            's' => $sugg,
            'ref' => !empty($reference['available'])
                ? [(string)$reference['level'], (int)$reference['sample'], $reference['min'], $reference['p25'], $reference['p50'], $reference['p75'], $reference['max']]
                : ['na', (int)($reference['sample'] ?? 0)],
        ];
        return substr(hash('sha256', self::TASK . '|' . json_encode($canon, JSON_UNESCAPED_UNICODE)), 0, 32);
    }

    // ================================================================ 响应工具

    /** 参考模式第一阶段响应：仅站内参考（不调模型/不占限流/不写日志；前端据此算建议价后再请求 AI 说明） */
    private function referenceOnlyResponse(array $reference, array $facts, array $meta): array
    {
        return [
            'enabled' => true,
            'channel' => 'pc_product_pricing',
            'reference_only' => true,
            'reference' => $reference,
            'ai' => [
                'available' => false,
                'text' => '',
                'source' => 'template',
                'model' => '',
                'cached' => false,
                'fallback_reason' => 'reference_only',
            ],
            'meta' => [
                'rule_version' => AiPcPriceAssistRules::RULE_VERSION,
                'prompt_version' => AiPcPriceAssistRules::PROMPT_VERSION,
                'template_version' => AiPcPriceAssistRules::TEMPLATE_VERSION,
                'latency_ms' => 0,
                'suggestions_count' => (int)$meta['suggestions_count'],
                'suggestions_sent' => 0,
                'group_count' => (int)$meta['group_count'],
                'reference_only' => true,
                'profit_policy' => AiPcPriceAssistRules::NOTE_PROFIT_POLICY,
                'generated_at' => date('Y-m-d H:i:s'),
            ],
        ];
    }

    private function disabledResponse(string $reason): array
    {
        $ref = AiPriceAssistRules::emptyReference(self::REFERENCE_CUSTOMER_TYPE);
        return [
            'enabled' => false,
            'reason' => $reason,
            'channel' => 'pc_product_pricing',
            'reference' => $ref,
            'ai' => [
                'available' => false,
                'text' => '',
                'source' => 'template',
                'model' => '',
                'cached' => false,
                'fallback_reason' => $reason,
            ],
            'meta' => [
                'rule_version' => AiPcPriceAssistRules::RULE_VERSION,
                'prompt_version' => AiPcPriceAssistRules::PROMPT_VERSION,
                'template_version' => AiPcPriceAssistRules::TEMPLATE_VERSION,
                'latency_ms' => 0,
                'suggestions_count' => 0,
                'suggestions_sent' => 0,
                'profit_policy' => AiPcPriceAssistRules::NOTE_PROFIT_POLICY,
                'generated_at' => date('Y-m-d H:i:s'),
            ],
        ];
    }

    // ================================================================ 审计日志（复用 eb_meishida_ai_prod_log）
    /**
     * 只写 eb_meishida_ai_prod_log（task=pc_price_assist）；只存摘要/不可逆 digest：
     * 不存原始输入、不存 AI 文案、不存商品名/商家名/联系人/手机号；失败不影响主流程。
     */
    private function writeLog(int $uid, int $merId, array $facts, array $reference, array $analysis, array $warnings, string $digest, array $opts): void
    {
        try {
            $tokensIn = (int)($opts['tokens_in'] ?? 0);
            $tokensOut = (int)($opts['tokens_out'] ?? 0);
            $result = [
                'channel' => 'pc',
                'mode' => (string)($facts['mode'] ?? 'margin'),
                'reference' => [
                    'available' => !empty($reference['available']),
                    'level' => (string)($reference['level'] ?? 'none'),
                    'sample' => (int)($reference['sample'] ?? 0),
                    'sample_raw' => (int)($reference['sample_raw'] ?? 0),
                    'excluded' => (int)($reference['excluded'] ?? 0),
                    'p25' => $reference['p25'] ?? null,
                    'p50' => $reference['p50'] ?? null,
                    'p75' => $reference['p75'] ?? null,
                    'unit' => (string)($reference['unit'] ?? ''),
                ],
                'ai' => [
                    'source' => (string)($opts['source'] ?? 'template'),
                    'available' => true,
                    'cached' => !empty($opts['is_cached']),
                    'fallback_reason' => (string)($opts['fallback_reason'] ?? ''),
                    'text_len' => (int)($opts['text_len'] ?? 0),
                ],
                'risk' => [
                    'below_cost' => !empty($analysis['below_cost']),
                    'near_cost' => !empty($analysis['near_cost']),
                    'thin_margin' => !empty($analysis['thin_margin']),
                    'below_cost_count' => (int)($analysis['below_cost_count'] ?? 0),
                    'min_margin_pct' => $analysis['min_margin_pct'] ?? null,
                    'max_margin_pct' => $analysis['max_margin_pct'] ?? null,
                ],
                'warnings' => array_values($warnings),
                'suggestions_count' => (int)($analysis['suggestion_count'] ?? 0),
                'group_count' => (int)($analysis['group_count'] ?? 0),
            ];
            $inputMeta = [
                'channel' => 'pc',
                'mode' => (string)($facts['mode'] ?? 'margin'),
                'cate_code' => (string)$facts['cate_code'],
                'has_cost' => (float)$facts['cost'] > 0 ? 1 : 0,
                'target_margin_pct' => round((float)$facts['target_margin'] * 100, 1),
                'tier2_mode' => (int)$facts['tier2']['mode'],
                'has_min_price' => !empty($facts['has_min_price']) ? 1 : 0,
                'has_tier2' => !empty($facts['has_tier2']) ? 1 : 0,
                'suggestions_count' => (int)$analysis['suggestion_count'],
                'group_count' => (int)$analysis['group_count'],
                'ref_available' => !empty($reference['available']) ? 1 : 0,
                'ref_level' => (string)($reference['level'] ?? 'none'),
                'ref_sample' => (int)($reference['sample'] ?? 0),
                'ref_excluded' => (int)($reference['excluded'] ?? 0),
                'has_product_id' => (int)$facts['product_id'] > 0 ? 1 : 0,
            ];
            $row = [
                'task' => self::TASK,
                'uid' => $uid,
                'mer_id' => $merId,
                'provider' => (string)($opts['provider'] ?? ''),
                'model' => (string)($opts['model'] ?? ''),
                'prompt_version' => AiPcPriceAssistRules::PROMPT_VERSION,
                'rule_version' => AiPcPriceAssistRules::RULE_VERSION,
                'source' => (string)($opts['source'] ?? 'template'),
                'degraded' => !empty($opts['degraded']) ? 1 : 0,
                'fallback_reason' => (string)($opts['fallback_reason'] ?? ''),
                'is_cached' => !empty($opts['is_cached']) ? 1 : 0,
                'latency_ms' => (int)($opts['latency_ms'] ?? 0),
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
                Log::warning('[msd_ai_pc_price] 日志写入失败：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
