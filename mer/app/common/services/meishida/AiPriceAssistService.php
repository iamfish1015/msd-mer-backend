<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 填价助手（1.0.268）· 服务编排
// | 入口：GET  /api/meishida/ai/price-assist/config（别名 /price-assist-config）
// |       POST /api/meishida/ai/price-assist
// | 硬边界（冻结契约 §2）：
// |   - 只返回「站内同品类参考区间 + AI/模板说明」；不重算/不改建议价、不写商品/档位/审核/业务表；
// |   - 参考只读 eb_product_tier_price JOIN eb_store_product（p.is_del=0（含已隐藏/未上架）AND t.status=1
// |     AND t.customer_type=请求值 AND t.min_qty=1 AND t.price>=MIN_SAMPLE_PRICE(1.0)；cate_code 精确→不足 20 放宽到一级类目）；
// |     1.0.269 整件口径：LEFT JOIN eb_store_product_attr_value（unique=attr_unique）排除半件 SKU（如「2.5kg×2包（半件）」）；
// |     <¥1 仅拦 0.01 支付测试/脏价（508/514）；门槛 20/含隐藏/tier2→tier1/排除当前商品不变；
// |     异常价剔除 price<=0 与 mean±3σ（样本标准差，单轮）；P25/P50/P75 线性插值（R-7）；
// |     排除当前 product_id；不返回商家/商品名；不联网；
// |   - 复用现有 AI 服务 AiAssistModelClient（AIOKK/DeepSeek；超时/重试/降级/usage；不新增供应商/密钥）；
// |   - 开关 msd_ai_price_assist_enabled 默认 '0'：关闭 → HTTP 200 enabled=false，不查参考/不调模型/不写日志；
// |   - AI 超时 5s（connect 2s）；无 key/超时/5xx/坏 JSON/非法输出/预算尽/限流/模型关闭 → 规则模板（source=template）；
// |   - 日志复用 eb_meishida_ai_prod_log（task=price_assist；只写摘要，不存原文/不存 PII/不存 AI 文案）；
// |   - 日预算/单价复用 W3 键 msd_ai_product_publish_budget/_price_in/_price_out；限流用独立 Redis 键。
// | 版本：RULE price-1.0 / PROMPT price-assist-v1 / TEMPLATE price-tpl-20261215-v1
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\AiProductLogRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class AiPriceAssistService
{
    // 配置键（eb_system_config_value.config_key 为 varchar(32)：enabled=27 / model=25，均 ≤32）
    const CONFIG_ENABLED = 'msd_ai_price_assist_enabled';
    const CONFIG_MODEL = 'msd_ai_price_assist_model';
    // 预算/单价沿用 W3 现有键（不新增预算键；按 eb_meishida_ai_prod_log 当日 cost_est 合计熔断）
    const CONFIG_BUDGET = 'msd_ai_product_publish_budget';
    const CONFIG_PRICE_IN = 'msd_ai_product_publish_price_in';
    const CONFIG_PRICE_OUT = 'msd_ai_product_publish_price_out';

    /** 限流（固定窗口，按商户）：10/分、60/日；仅 AI 模型调用前检查，参考统计不受限 */
    const LIMITS = [
        'merchant' => ['min' => 10, 'day' => 60],
    ];

    /** AI 成功结果缓存（按商户隔离；命中不耗 token、不占限流/预算；仅缓存 AI 文案，不缓存参考） */
    const CACHE_TTL = 300;
    /**
     * 输出预算：deepseek-flash 为推理型模型（实测 reasoning 200–600 tokens + 正文 ~60–100 tokens）；
     * 精简 prompt 后 800 tokens 可完整闭合（700 时偶发 finish=length 空响应，360 时约一半概率被 reasoning 吃满）。
     */
    const MAX_TOKENS = 800;
    const MAX_PAYLOAD_BYTES = 65536;
    /** 单次模型请求超时（秒）：实测成功 1.7–3.5s；超时 5s（不重试）；空响应由既有客户端重试 1 次，前端 12s 兜底 */
    const MODEL_TIMEOUT = 5;
    const MODEL_CONNECT_TIMEOUT = 2;
    const MODEL_TEMPERATURE = 0.2;

    const TASK = 'price_assist';

    /** @var AiAssistModelClient */
    private $model;
    /** @var AiProductLogRepository */
    private $logRepo;

    public function __construct()
    {
        $this->model = new AiAssistModelClient(self::modelConfig());
        $this->logRepo = new AiProductLogRepository();
    }

    /** 演练/单测注入模型客户端（生产不注入；用于模拟无 key/超时/5xx/坏 JSON/非法输出） */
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

    /** 复用现有 AI 服务客户端；仅覆盖输出规模/温度/超时（超时 5s） */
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
     * 商户身份：uid → 归属店（scope-batch2，2026-12-20）
     *
     * 原实现 `order('role asc, id asc')->value('mer_id')` 取第一条绑定：一账号多店时
     * （uid18 = mer43 店主 + mer46 员工）AI 填价/拍图填参会整体落在 mer46，
     * 属「按 uid 猜店」；AI 日志与商品归属校验也随之用错店。
     * 现统一委托 MerchantProductRepository::resolveMerchantScope()（fail-closed）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 契约保持：无绑定仍返回 0（调用方据此回 not_merchant_staff / no_permission）；
     * 真歧义原样抛出 → 400，绝不静默挑一家店。
     */
    public function staffMerId(int $uid): int
    {
        if ($uid <= 0) return 0;
        try {
            return app()->make(MerchantProductRepository::class)->resolveMerchantScope($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            return 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 访问判定：总开关 + 商户 staff（price-assist 独立于 W3 发布 AI 开关/灰度）。
     * @return array{ok:bool,reason:string,mer_id:int,uid:int,switch_on:bool}
     */
    public function access(int $uid): array
    {
        $switchOn = $this->enabled();
        $merId = $this->staffMerId($uid);
        $ok = $switchOn && $merId > 0;
        $reason = $ok ? '' : (!$switchOn ? 'switch_off' : 'not_merchant_staff');
        return ['ok' => $ok, 'reason' => $reason, 'mer_id' => $merId, 'uid' => $uid, 'switch_on' => $switchOn];
    }

    /** 日预算信息（读 AI 日志表；与 W3 共用日预算键与当日成本合计） */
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

    /** 配置（不查参考、不调模型、不写日志、不占限流；前端据此隐藏入口） */
    public function config(int $uid): array
    {
        $access = $this->access($uid);
        $budget = $this->budgetInfo();
        return [
            'enabled' => (bool)$access['ok'],
            'price_assist_enabled' => (bool)$access['ok'],
            'reason' => (string)$access['reason'],
            'model_enabled' => $this->modelEnabled(),
            'customer_types' => AiPriceAssistRules::CUSTOMER_TYPES,
            'customer_type_names' => AiPriceAssistRules::CUSTOMER_TYPE_NAMES,
            'sample_min' => AiPriceAssistRules::SAMPLE_MIN,
            'limits' => [
                'merchant' => self::LIMITS['merchant'],
                'cache_ttl' => self::CACHE_TTL,
            ],
            'reference' => [
                'sample_min' => AiPriceAssistRules::SAMPLE_MIN,
                'min_qty' => AiPriceAssistRules::MIN_QTY_BASIS,
                'level_fallback' => 'tier1',
                // 1.0.269 整件参考：排除半件 SKU（attr_value.sku 含半件词）+ <¥1 测试/脏价；异常价仍 mean±3σ
                'outlier_rule' => 'price>=1 & 整件SKU(排除半件) & mean±3σ',
                'quantile' => 'linear(R-7)',
            ],
            'budget' => $budget,
            'rule_version' => AiPriceAssistRules::RULE_VERSION,
            'prompt_version' => AiPriceAssistRules::PROMPT_VERSION,
            'template_version' => AiPriceAssistRules::TEMPLATE_VERSION,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ================================================================ 入口

    /**
     * 参考 + AI 说明（开关关闭/非商户/降级均不抛异常；仅参数非法抛 ValidateException → 控制器 400）。
     * @return array 或 ['__deny'=>'not_merchant_staff']
     */
    public function assist(int $uid, array $raw): array
    {
        // 1) 开关优先：关闭 → 200 enabled=false；不查参考、不调模型、不写日志
        if (!$this->enabled()) {
            return $this->disabledResponse('switch_off');
        }
        // 2) 商户 staff 校验（独立于 W3 发布 AI 开关/灰度）
        $merId = $this->staffMerId($uid);
        if ($merId <= 0) {
            return ['__deny' => 'not_merchant_staff'];
        }

        $t0 = microtime(true);
        $this->guardPayload($raw);
        $norm = AiPriceAssistRules::normalizeRequest($raw);
        if (empty($norm['ok'])) {
            throw new ValidateException((string)$norm['error']);
        }
        $facts = $norm['facts'];
        $meta = $norm['meta'];

        // 3) 参考区间（站内只读；本功能不写业务表）
        $cateCode = (string)$facts['cate_code'];
        if ($cateCode === '' && (int)$facts['product_id'] > 0) {
            $cateCode = $this->productCateCode((int)$facts['product_id']);
            $facts['cate_code'] = $cateCode;
        }
        try {
            $reference = $this->fetchReference($cateCode, (string)$facts['customer_type'], (int)$facts['product_id']);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_price] reference 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            $reference = AiPriceAssistRules::emptyReference((string)$facts['customer_type']);
            $reference['cate_code'] = $cateCode;
        }

        // 4) 派生量 + 规则模板（只解释，不重算价）
        $analysis = AiPriceAssistRules::analyze($facts);
        $template = AiPriceAssistRules::template($facts, $reference, $analysis);
        $warnings = AiPriceAssistRules::warnings($facts, $reference, $analysis);
        $digest = $this->digest($facts, $reference, $analysis);

        // 5) AI 说明（可降级；不抛异常）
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
                        $payload = AiPriceAssistRules::buildAiPayload($facts, $reference, $analysis);
                        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        if (!is_string($payloadJson) || $payloadJson === '' || AiPriceAssistRules::scanPii($payloadJson)) {
                            $fallback = 'payload_unsafe';
                        } else {
                            $messages = [
                                ['role' => 'system', 'content' => AiPriceAssistRules::systemPrompt()],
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
                                $valid = AiPriceAssistRules::validateModelOutput((string)($res['content'] ?? ''), $facts, $reference, $analysis);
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
                'rule_version' => AiPriceAssistRules::RULE_VERSION,
                'prompt_version' => AiPriceAssistRules::PROMPT_VERSION,
                'template_version' => AiPriceAssistRules::TEMPLATE_VERSION,
                'latency_ms' => $latency,
                'suggestions_count' => (int)$meta['suggestions_count'],
                'suggestions_sent' => (int)$meta['suggestions_sent'],
                'generated_at' => date('Y-m-d H:i:s'),
            ],
        ];

        // 6) 审计日志（只写 eb_meishida_ai_prod_log；不存原文/PII/AI 文案；失败不影响响应）
        $this->writeLog($uid, $merId, $facts, $reference, $analysis, $warnings, $digest, [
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

    // ================================================================ 参考区间（站内只读）

    /**
     * 参考区间：精确二级类目（tier2）≥20 → 用；否则放宽到一级类目（tier1）再判断；仍 <20 → available=false。
     * 仅 SELECT eb_product_tier_price / eb_store_product / eb_store_product_attr_value（仅 SKU 标签过滤，不返回）/ msd_cate_def；不写任何表。
     */
    public function fetchReference(string $cateCode, string $customerType, int $productId): array
    {
        $cateCode = trim($cateCode);
        $base = AiPriceAssistRules::emptyReference($customerType);
        if ($cateCode === '') {
            $base['l1'] = '';
            $base['l2'] = '';
            return $base;
        }
        $isL1 = strlen($cateCode) <= 2;
        $l1Code = substr($cateCode, 0, 2);
        $names = $this->categoryNames($cateCode, $l1Code);
        $base['cate_code'] = $cateCode;
        $base['l1'] = $names['l1'];
        $base['l2'] = $names['l2'];

        $tier2 = null;
        if (!$isL1) {
            $rows2 = $this->sampleRows($cateCode, $customerType, $productId, false);
            $tier2 = AiPriceAssistRules::summarizeSamples($rows2);
            if ((int)$tier2['sample'] >= AiPriceAssistRules::SAMPLE_MIN) {
                return $this->referenceAvailable($base, $tier2, 'tier2');
            }
        }
        $rows1 = $this->sampleRows($l1Code, $customerType, $productId, true);
        $tier1 = AiPriceAssistRules::summarizeSamples($rows1);
        if ((int)$tier1['sample'] >= AiPriceAssistRules::SAMPLE_MIN) {
            return $this->referenceAvailable($base, $tier1, 'tier1');
        }

        // 仍不足 20：available=false；sample 取放宽后（tier1）有效样本数，便于前端显示「样本不足（n=x）」
        $base['available'] = false;
        $base['level'] = $isL1 ? 'tier1' : 'tier1';
        $base['sample'] = (int)$tier1['sample'];
        $base['sample_raw'] = (int)$tier1['raw'];
        $base['excluded'] = (int)$tier1['excluded'];
        $base['note'] = AiPriceAssistRules::NOTE_REF_UNAVAILABLE;
        if (!$isL1 && is_array($tier2)) {
            $base['tier2_sample'] = (int)$tier2['sample'];
            $base['tier1_sample'] = (int)$tier1['sample'];
        }
        return $base;
    }

    /**
     * 参考样本查询（只选 price/unit_name；不选商家名/商品名）。
     * 口径（方案 A，2026-12-15）：平台同品类非删除商品挂价——含已隐藏/未上架（is_del=0 即可，不要求 is_show=1）。
     * 口径（方案 C，1.0.269 整件参考）：在方案 A 基础上：
     *  - LEFT JOIN eb_store_product_attr_value（product_id + unique=attr_unique）；SKU 标签为半件（isHalfSku）的行剔除；
     *  - t.price >= MIN_SAMPLE_PRICE(1.0)：排除支付测试/脏价（生产 1101 的 508/514 ¥0.01），真实挂价不受影响；
     *  - 门槛 20、含隐藏口径、异常价 3σ、tier2→tier1 放宽、排除当前 product_id 均不变。
     * 一键退化 B：删除下方 `->where('t.price', '>=', ...)` 并将 MIN_SAMPLE_PRICE 改 0.0，即只排半件不排 <¥1。
     */
    private function sampleRows(string $code, string $customerType, int $productId, bool $prefix): array
    {
        $q = Db::name('product_tier_price')->alias('t')
            ->join('store_product p', 'p.product_id = t.product_id')
            ->join('store_product_attr_value av', 'av.product_id = t.product_id AND av.`unique` = t.attr_unique', 'left')
            ->where('p.is_del', 0)
            ->where('t.status', 1)
            ->where('t.customer_type', $customerType)
            ->where('t.min_qty', AiPriceAssistRules::MIN_QTY_BASIS)
            // 口径 C：<¥1 视为支付测试/脏价，不计入参考（退化 B 时删本行 + MIN_SAMPLE_PRICE=0.0）
            ->where('t.price', '>=', AiPriceAssistRules::MIN_SAMPLE_PRICE)
            ->where('t.price', '<=', AiPriceAssistRules::MAX_PRICE);
        if ($prefix) {
            $q->where('p.cate_code', 'like', $code . '%');
        } else {
            $q->where('p.cate_code', $code);
        }
        if ($productId > 0) {
            $q->where('p.product_id', '<>', $productId);
        }
        $rows = $q->field('t.price,p.unit_name,av.sku')->select()->toArray();
        if (!is_array($rows)) {
            return [];
        }
        // 口径 C：整件参考——排除半件 SKU 挂价（SKU 标签含半件词）；无 SKU 标签（单规格）按整件保留。
        // 只回传 price/unit_name 给统计，SKU 标签不进入响应/日志（隐私边界不变）。
        $out = [];
        foreach ($rows as $r) {
            if (AiPriceAssistRules::isHalfSku((string)($r['sku'] ?? ''))) {
                continue;
            }
            $out[] = ['price' => $r['price'] ?? 0, 'unit_name' => $r['unit_name'] ?? ''];
        }
        return $out;
    }

    private function referenceAvailable(array $base, array $s, string $level): array
    {
        $base['available'] = true;
        $base['level'] = $level;
        $base['sample'] = (int)$s['sample'];
        $base['sample_raw'] = (int)$s['raw'];
        $base['excluded'] = (int)$s['excluded'];
        $base['min'] = $s['min'];
        $base['p25'] = $s['p25'];
        $base['p50'] = $s['p50'];
        $base['p75'] = $s['p75'];
        $base['max'] = $s['max'];
        $base['unit'] = ($s['unit'] ?? '') !== '' ? (string)$s['unit'] : '件';
        $base['note'] = AiPriceAssistRules::NOTE_REF_AVAILABLE;
        return $base;
    }

    /** 分类名（只读 msd_cate_def；失败静默回退空串，不影响参考统计） */
    private function categoryNames(string $cateCode, string $l1Code): array
    {
        $l1 = '';
        $l2 = '';
        try {
            if (strlen($cateCode) > 2) {
                $row = Db::table('msd_cate_def')->where('code', $cateCode)->field('parent_code,name')->find();
                if (is_array($row)) {
                    $l2 = (string)($row['name'] ?? '');
                    $pc = (string)($row['parent_code'] ?? '');
                    if ($pc !== '') $l1Code = $pc;
                }
            }
            if ($l1Code !== '') {
                $n = Db::table('msd_cate_def')->where('code', $l1Code)->value('name');
                if ($n !== null && $n !== '') $l1 = (string)$n;
            }
        } catch (\Throwable $e) {
        }
        return ['l1' => $l1, 'l2' => $l2];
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

    /** 限流缓存键（供测试/清理复用） */
    public static function rateKeys(int $merId): array
    {
        $now = time();
        return [
            'min' => 'msd_ai_price_rl_m' . $merId . '_' . intdiv($now, 60),
            'day' => 'msd_ai_price_rl_d' . $merId . '_' . date('Ymd', $now),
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
            // 缓存不可用时放行（由模型/预算兜底），不阻断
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
        return 'msd_ai_price_ai_m' . $merId . '_' . $digest;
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
            throw new ValidateException(AiPriceAssistRules::MSG_TOO_LARGE);
        }
    }

    /** 输入摘要（不可逆）：用于缓存键与日志 input_digest；不含原文/商品名/PII */
    private function digest(array $facts, array $reference, array $analysis): string
    {
        $sugg = [];
        foreach ((array)$facts['suggestions'] as $s) {
            $sugg[] = [$s['sku_key'], $s['customer_type'], $s['min_qty'], $s['price']];
        }
        $canon = [
            'cate' => (string)$facts['cate_code'],
            'ct' => (string)$facts['customer_type'],
            'cost' => (float)$facts['cost'],
            'half_cost' => (float)$facts['half_cost'],
            'tm' => (float)$facts['target_margin'],
            'sp' => (float)$facts['sku_price'],
            'hsp' => (float)$facts['half_sku_price'],
            's' => $sugg,
            'ref' => !empty($reference['available'])
                ? [
                    (string)$reference['level'], (int)$reference['sample'],
                    $reference['min'], $reference['p25'], $reference['p50'], $reference['p75'], $reference['max'],
                ]
                : ['na', (int)($reference['sample'] ?? 0)],
        ];
        return substr(hash('sha256', self::TASK . '|' . json_encode($canon, JSON_UNESCAPED_UNICODE)), 0, 32);
    }

    // ================================================================ 响应工具

    /** 开关关闭响应（HTTP 200；不查参考/不调模型/不写日志） */
    private function disabledResponse(string $reason): array
    {
        $ref = AiPriceAssistRules::emptyReference('');
        return [
            'enabled' => false,
            'reason' => $reason,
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
                'rule_version' => AiPriceAssistRules::RULE_VERSION,
                'prompt_version' => AiPriceAssistRules::PROMPT_VERSION,
                'template_version' => AiPriceAssistRules::TEMPLATE_VERSION,
                'latency_ms' => 0,
                'suggestions_count' => 0,
                'suggestions_sent' => 0,
                'generated_at' => date('Y-m-d H:i:s'),
            ],
        ];
    }

    // ================================================================ 审计日志（复用 eb_meishida_ai_prod_log）
    /**
     * 只写 eb_meishida_ai_prod_log（task=price_assist）；只存摘要/不可逆 digest：
     * 不存原始输入、不存 AI 文案、不存商品名/商家名/联系人/手机号；失败不影响主流程。
     */
    private function writeLog(int $uid, int $merId, array $facts, array $reference, array $analysis, array $warnings, string $digest, array $opts): void
    {
        try {
            $tokensIn = (int)($opts['tokens_in'] ?? 0);
            $tokensOut = (int)($opts['tokens_out'] ?? 0);
            $result = [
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
                'warnings' => array_values($warnings),
                'half_cost_assumed' => !empty($facts['half_cost_assumed']),
                'half_used' => !empty($facts['half_used']),
                'suggestions_count' => (int)$analysis['suggestion_count'],
            ];
            $inputMeta = [
                'cate_code' => (string)$facts['cate_code'],
                'customer_type' => (string)$facts['customer_type'],
                'has_cost' => (float)$facts['cost'] > 0 ? 1 : 0,
                'has_sku_price' => ((float)$facts['sku_price'] > 0 || (float)$facts['half_sku_price'] > 0) ? 1 : 0,
                'suggestions_count' => (int)$analysis['suggestion_count'],
                'half_used' => !empty($facts['half_used']) ? 1 : 0,
                'half_cost_assumed' => !empty($facts['half_cost_assumed']) ? 1 : 0,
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
                'prompt_version' => AiPriceAssistRules::PROMPT_VERSION,
                'rule_version' => AiPriceAssistRules::RULE_VERSION,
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
                Log::warning('[msd_ai_price] 日志写入失败：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
