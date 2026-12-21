<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品一键包装露出信息（P0 · 1.0.267）· 服务编排
// | 入口：GET  /api/meishida/ai/product-pack-config
// |       POST /api/meishida/ai/product-pack-plan
// |       POST /api/meishida/ai/product-pack-generate
// | 硬边界：
// |   - 只返回候选/建议；不写商品/审核/业务表、不自动保存/提交；只写 AI 日志表；
// |   - 复用 P0 AiAssistModelClient（AIOKK/DeepSeek；超时/重试/降级/usage；不写第二套 HTTP）；
// |   - 开关 msd_ai_product_pack_enabled 默认 '0'：关闭 → 写接口 403，不调模型不写日志；
// |   - 规则为主：plan 默认纯规则秒回（不调模型）；generate 模型失败/无 key/超时/坏 JSON/
// |     非法输出/PII 闸门/限流/超预算 → 规则+模板完整 8 块 + degraded=true；
// |   - 不编造价格/资质/销量/产地/品牌/执行标准/SC；PII 不传模型、不落日志；
// |   - 缓存 600s（仅模型成功结果；按商户隔离）；限流（商户 10/分 40/日、任务 6/分、换一换 3/分）；
// |     日预算（默认 ¥100，独立配置）；日志新表 eb_meishida_ai_product_pack_log。
// | 版本：RULE pack-1.0 / PROMPT pack-gen-v1 / pack-plan-v1 / TEMPLATE pack-tpl-20261215-v1
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\AiProductPackLogRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class AiProductPackService
{
    // 配置键（eb_system_config_value.config_key 为 varchar(32)，以下均 ≤32 字符）
    const CONFIG_ENABLED = 'msd_ai_product_pack_enabled';
    const CONFIG_MODEL = 'msd_ai_product_pack_model';
    const CONFIG_PLAN_POLISH = 'msd_ai_product_pack_plan_polish';
    const CONFIG_BUDGET = 'msd_ai_product_pack_budget';
    const CONFIG_PRICE_IN = 'msd_ai_product_pack_price_in';
    const CONFIG_PRICE_OUT = 'msd_ai_product_pack_price_out';

    const CACHE_TTL = 600;
    // 输出预算：实测 deepseek-flash 完整 JSON 约 2000–3300 tokens（v2 提示词要求精炼后更低）；4096 防截断
    const MAX_TOKENS = 4096;
    const MAX_PAYLOAD_BYTES = 65536;
    const MODEL_TIMEOUT = 35;

    /** 限流（固定窗口）：商户 10/分、40/日；任务 6/分；换一换 3/分 */
    const LIMITS = [
        'merchant' => ['min' => 10, 'day' => 40],
        'task' => ['min' => 6],
        'variant' => ['min' => 3],
    ];

    const TASK_PLAN = 'plan';
    const TASK_GENERATE = 'generate';

    /** @var AiAssistModelClient */
    private $model;
    /** @var AiProductPackLogRepository */
    private $logRepo;

    public function __construct()
    {
        $this->model = new AiAssistModelClient(self::modelConfig());
        $this->logRepo = new AiProductPackLogRepository();
    }

    /** 演练/单测注入模型客户端（生产不注入；用于模拟无 key/超时/5xx/坏 JSON/非法输出） */
    public function setModelClient(AiAssistModelClient $client): void
    {
        $this->model = $client;
    }

    public function setLogRepository(AiProductPackLogRepository $repo): void
    {
        $this->logRepo = $repo;
    }

    public function modelClient(): AiAssistModelClient
    {
        return $this->model;
    }

    /** 复用 P0 客户端；仅覆盖输出规模/温度/超时（仍走 P0 的 AIOKK/重试/降级/usage） */
    public static function modelConfig(): array
    {
        return array_merge(AiAssistModelClient::defaultConfig(), [
            'max_tokens' => self::MAX_TOKENS,
            'temperature' => 0.45,
            'timeout' => self::MODEL_TIMEOUT,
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

    public function planPolishEnabled(): bool
    {
        try {
            return (string)systemConfigNoCache(self::CONFIG_PLAN_POLISH) === '1';
        } catch (\Throwable $e) {
            return false;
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

    /** 权限/开关判定（config 与写接口共用；写接口由 controller 先判开关） */
    public function access(int $uid): array
    {
        $switchOn = $this->enabled();
        $merId = $this->staffMerId($uid);
        $ok = $switchOn && $merId > 0;
        $reason = $ok ? '' : (!$switchOn ? 'switch_off' : 'not_merchant_staff');
        return ['ok' => $ok, 'reason' => $reason, 'mer_id' => $merId, 'uid' => $uid, 'switch_on' => $switchOn];
    }

    /** 日预算信息（读日志表；异常时 0） */
    public function budgetInfo(): array
    {
        $daily = (float)$this->cfg(self::CONFIG_BUDGET, '100');
        $used = 0.0;
        try {
            $used = $this->logRepo->todayCostCny(date('Y-m-d 00:00:00'));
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
            'price_in' => (float)$this->cfg(self::CONFIG_PRICE_IN, '2'),
            'price_out' => (float)$this->cfg(self::CONFIG_PRICE_OUT, '8'),
        ];
    }

    /** 配置（不调模型、不写日志、不占限流） */
    public function config(int $uid): array
    {
        $access = $this->access($uid);
        $budget = $this->budgetInfo();
        return [
            'enabled' => (bool)$access['ok'],
            'web' => false,
            'reason' => (string)$access['reason'],
            'model_enabled' => $this->modelEnabled(),
            'plan_polish' => $this->planPolishEnabled(),
            'limits' => [
                'merchant' => self::LIMITS['merchant'],
                'task' => self::LIMITS['task'],
                'variant' => self::LIMITS['variant'],
                'cache_ttl' => self::CACHE_TTL,
                'questions' => ['min' => AiProductPackRules::QUESTIONS_MIN, 'max' => AiProductPackRules::QUESTIONS_MAX],
                'title_max' => AiProductPackRules::TITLE_MAX,
                'point_max' => AiProductPackRules::POINT_MAX,
                'keyword_max' => AiProductPackRules::KEYWORD_MAX_LEN,
            ],
            'budget' => $budget,
            'disclaimer' => AiProductPackRules::DISCLAIMER,
            'rule_version' => AiProductPackRules::RULE_VERSION,
            'prompt_version' => AiProductPackRules::PROMPT_GEN,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ================================================================ 入口
    /**
     * 追问规划（默认纯规则、秒回；plan_polish=1 时模型润色 why/hint）
     * @return array 或 ['__deny'=>'switch_off'|'no_permission']
     */
    public function plan(int $uid, array $raw): array
    {
        if (!$this->enabled()) return ['__deny' => 'switch_off'];
        $merId = $this->staffMerId($uid);
        if ($merId <= 0) return ['__deny' => 'no_permission'];
        try {
            return $this->planInner($uid, $merId, $raw);
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_pack] plan 异常：' . $e->getMessage());
                $this->writeLog(self::TASK_PLAN, $uid, $merId, substr(hash('sha256', 'plan_error|' . $e->getMessage()), 0, 32), [
                    'status' => 'error', 'degraded_reason' => 'internal_error', 'result' => null,
                ]);
            } catch (\Throwable $ignore) {
            }
            throw $e;
        }
    }

    /**
     * 生成露出信息包（8 块）；支持换一换 variant 0|1|2；模型失败一律规则兜底（200）
     * @return array 或 ['__deny'=>'switch_off'|'no_permission']
     */
    public function generate(int $uid, array $raw): array
    {
        if (!$this->enabled()) return ['__deny' => 'switch_off'];
        $merId = $this->staffMerId($uid);
        if ($merId <= 0) return ['__deny' => 'no_permission'];
        try {
            return $this->generateInner($uid, $merId, $raw);
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_pack] generate 异常：' . $e->getMessage());
                $this->writeLog(self::TASK_GENERATE, $uid, $merId, substr(hash('sha256', 'gen_error|' . $e->getMessage()), 0, 32), [
                    'status' => 'error', 'degraded_reason' => 'internal_error', 'result' => null,
                ]);
            } catch (\Throwable $ignore) {
            }
            throw $e;
        }
    }

    // ================================================================ plan 实现
    private function planInner(int $uid, int $merId, array $raw): array
    {
        $t0 = microtime(true);
        $this->guardPayload($raw);
        if (array_key_exists('answers', $raw) && $raw['answers'] !== null && !is_array($raw['answers'])) {
            throw new ValidateException(AiProductPackRules::MSG_BAD_ANSWERS);
        }
        $norm = AiProductPackRules::normalizeInput($raw);
        if (empty($norm['meta']['input_ok'])) throw new ValidateException(AiProductPackRules::MSG_BAD_INPUT);
        $facts = $norm['facts'];
        $sources = $norm['sources'];
        $meta = $norm['meta'];

        $plan = AiProductPackRules::buildPlan($facts);
        $hash = AiProductPackRules::payloadHash(self::TASK_PLAN, $merId, $facts, $sources, 0);

        $degraded = false;
        $fallback = '';
        $source = 'rule';
        $ruleOnly = true;
        $status = 'rule_only';
        $attempted = false;
        $tokensIn = 0;
        $tokensOut = 0;
        $modelFiltered = false;
        $warnings = [];

        if ($this->planPolishEnabled()) {
            $degraded = true;
            $ruleOnly = false;
            $status = 'degraded';
            if (!$this->model->configured()) {
                $fallback = 'no_key';
            } else {
                $rl = $this->rateLimit($merId, self::TASK_PLAN, 0);
                if ($rl !== '') {
                    $fallback = $rl;
                } else {
                    $budget = $this->budgetCheck();
                    if ($budget !== '') {
                        $fallback = $budget;
                    } else {
                        $payload = AiProductPackRules::planUserPayload($facts, $plan);
                        $pii = AiProductPackRules::scanPii((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
                        if ($pii) {
                            $fallback = 'payload_unsafe';
                        } else {
                            $messages = [
                                ['role' => 'system', 'content' => AiProductPackRules::planSystemPrompt()],
                                ['role' => 'user', 'content' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE)],
                            ];
                            $attempted = true;
                            $res = $this->model->chat($messages);
                            $tokensIn = (int)($res['tokens_in'] ?? 0);
                            $tokensOut = (int)($res['tokens_out'] ?? 0);
                            if (!empty($res['ok'])) {
                                $parsed = $this->parseJson((string)($res['content'] ?? ''));
                                if (is_array($parsed)) {
                                    if (isset($parsed['data']) && is_array($parsed['data']) && !isset($parsed['reasons']) && !isset($parsed['hint'])) {
                                        $parsed = $parsed['data'];
                                    }
                                    $applied = AiProductPackRules::applyPlanPolish($plan, $parsed, $facts);
                                    if (!empty($applied['changed'])) {
                                        $plan = $applied['plan'];
                                        $degraded = false;
                                        $fallback = '';
                                        $source = 'model';
                                        $ruleOnly = false;
                                        $status = 'ok';
                                        $modelFiltered = !empty($applied['filtered']);
                                    } else {
                                        $fallback = 'model_invalid_output';
                                        $modelFiltered = !empty($applied['filtered']);
                                    }
                                } else {
                                    $fallback = 'model_bad_json';
                                }
                            } else {
                                $fallback = (string)($res['fallback_reason'] ?? 'model_error');
                            }
                        }
                    }
                }
            }
            if ($degraded) {
                $warnings[] = ['code' => 'degraded', 'level' => 'yellow', 'text' => 'AI 润色暂不可用（' . AiProductPackRules::reasonText($fallback) . '），已使用规则生成的问题与提示；可稍后重试。'];
                if (in_array($fallback, ['rate_limited', 'variant_rate_limited'], true)) {
                    $warnings[] = ['code' => 'rate_limited', 'level' => 'yellow', 'text' => '操作较频繁，本次已使用规则生成；请稍后重试。'];
                }
                if ($fallback === 'budget_exceeded') {
                    $warnings[] = ['code' => 'budget_exceeded', 'level' => 'yellow', 'text' => '今日 AI 文案预算已用完，本次已使用规则生成；明日自动恢复。'];
                }
            } elseif ($modelFiltered) {
                $warnings[] = ['code' => 'model_filtered', 'level' => 'yellow', 'text' => 'AI 润色部分内容含违规/联系方式，已忽略并使用规则文案。'];
            }
        }

        $latency = $this->elapsedMs($t0);
        $modelUsed = $attempted ? $this->model->model() : '';
        $missingKeys = array_column($plan['completeness']['missing'], 'key');
        $resp = [
            'completeness' => $plan['completeness'],
            'questions' => $plan['questions'],
            'pack_hint' => $plan['pack_hint'],
            'warnings' => $warnings,
            'degraded' => $degraded,
            'cached' => false,
            'fallback_reason' => $fallback,
            'source' => $source,
            'rule_only' => $ruleOnly,
            'disclaimer' => AiProductPackRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
            'meta' => [
                'rule_version' => AiProductPackRules::RULE_VERSION,
                'prompt_version' => AiProductPackRules::PROMPT_PLAN,
                'template_version' => AiProductPackRules::TEMPLATE_VERSION,
                'model' => $modelUsed,
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'latency_ms' => $latency,
            ],
        ];

        $this->writeLog(self::TASK_PLAN, $uid, $merId, $hash, [
            'status' => $status,
            'degraded_reason' => $fallback,
            'model' => $modelUsed,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'elapsed_ms' => $latency,
            'warnings_count' => count($warnings),
            'variant' => 0,
            'result' => [
                'score' => (int)$plan['completeness']['score'],
                'known_count' => count($plan['completeness']['known']),
                'missing' => $missingKeys,
                'questions' => array_column($plan['questions'], 'key'),
                'degraded' => $degraded,
                'fallback_reason' => $fallback,
                'source' => $source,
                'rule_only' => $ruleOnly,
                'warnings' => array_column($warnings, 'code'),
            ],
        ]);
        return $resp;
    }

    // ================================================================ generate 实现
    private function generateInner(int $uid, int $merId, array $raw): array
    {
        $t0 = microtime(true);
        $this->guardPayload($raw);
        if (array_key_exists('answers', $raw) && $raw['answers'] !== null && !is_array($raw['answers'])) {
            throw new ValidateException(AiProductPackRules::MSG_BAD_ANSWERS);
        }
        $variant = isset($raw['variant']) ? (int)$raw['variant'] : 0;
        if ($variant < 0) $variant = 0;
        if ($variant > 2) $variant = 2;

        $norm = AiProductPackRules::normalizeInput($raw);
        if (empty($norm['meta']['input_ok'])) throw new ValidateException(AiProductPackRules::MSG_BAD_INPUT);
        $facts = $norm['facts'];
        $sources = $norm['sources'];
        $meta = $norm['meta'];
        $missingAfter = AiProductPackRules::missingKeys($facts);
        $digest = AiProductPackRules::payloadHash(self::TASK_GENERATE, $merId, $facts, $sources, $variant);
        $cacheKey = self::cacheKey($merId, $digest);
        $modelOn = $this->modelEnabled();

        // 1) 缓存命中（仅模型开启时；模型成功结果才缓存；命中不耗 token、不占限流）
        if ($modelOn) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached) && isset($cached['pack']) && is_array($cached['pack'])) {
                $latency = $this->elapsedMs($t0);
                $pack = $cached['pack'];
                $warnings = (array)($cached['warnings'] ?? []);
                $missing = (array)($cached['missing_after'] ?? $missingAfter);
                $resp = [
                    'pack' => $pack,
                    'warnings' => $warnings,
                    'degraded' => false,
                    'cached' => true,
                    'variant' => $variant,
                    'missing_after' => $missing,
                    'fallback_reason' => '',
                    'source' => 'cache',
                    'rule_only' => false,
                    'disclaimer' => AiProductPackRules::DISCLAIMER,
                    'generated_at' => date('Y-m-d H:i:s'),
                    'meta' => [
                        'rule_version' => AiProductPackRules::RULE_VERSION,
                        'prompt_version' => AiProductPackRules::PROMPT_GEN,
                        'template_version' => AiProductPackRules::TEMPLATE_VERSION,
                        'model' => '',
                        'tokens_in' => 0,
                        'tokens_out' => 0,
                        'latency_ms' => $latency,
                    ],
                ];
                $this->writeLog(self::TASK_GENERATE, $uid, $merId, $digest, [
                    'status' => 'cached',
                    'degraded_reason' => '',
                    'model' => '',
                    'tokens_in' => 0,
                    'tokens_out' => 0,
                    'elapsed_ms' => $latency,
                    'warnings_count' => count($warnings),
                    'variant' => $variant,
                    'result' => AiProductPackRules::logSummary($pack, $warnings, $missing, false, '', 'cache', false),
                ]);
                return $resp;
            }
        }

        // 2) 生成（模型 or 规则降级）
        $degraded = false;
        $fallback = '';
        $source = 'rule';
        $ruleOnly = false;
        $status = 'ok';
        $attempted = false;
        $tokensIn = 0;
        $tokensOut = 0;
        $modelFiltered = false;
        $pack = null;

        if (!$modelOn) {
            // 显式规则模式：不调模型、不占限流/预算
            $pack = AiProductPackRules::localPack($facts, $sources, $variant);
            $fallback = 'model_off';
            $source = 'rule';
            $ruleOnly = true;
            $status = 'rule_only';
        } else {
            $failReason = '';
            $rl = $this->rateLimit($merId, self::TASK_GENERATE, $variant);
            if ($rl !== '') {
                $failReason = $rl;
            } elseif (!$this->model->configured()) {
                $failReason = 'no_key';
            } else {
                $budget = $this->budgetCheck();
                if ($budget !== '') {
                    $failReason = $budget;
                } else {
                    $payload = AiProductPackRules::genUserPayload($facts, $sources, $variant);
                    $pii = AiProductPackRules::scanPii((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
                    if ($pii) {
                        $failReason = 'payload_unsafe';
                    } else {
                        $messages = [
                            ['role' => 'system', 'content' => AiProductPackRules::genSystemPrompt()],
                            ['role' => 'user', 'content' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE)],
                        ];
                        $attempted = true;
                        $res = $this->model->chat($messages);
                        $tokensIn = (int)($res['tokens_in'] ?? 0);
                        $tokensOut = (int)($res['tokens_out'] ?? 0);
                        if (!empty($res['ok'])) {
                            $parsed = $this->parseJson((string)($res['content'] ?? ''));
                            if (is_array($parsed)) {
                                if (isset($parsed['pack']) && is_array($parsed['pack']) && !isset($parsed['titles'])) $parsed = $parsed['pack'];
                                if (isset($parsed['data']) && is_array($parsed['data']) && !isset($parsed['titles']) && isset($parsed['data']['titles']) && isset($parsed['data']['selling_points'])) {
                                    $parsed = $parsed['data'];
                                }
                                $built = AiProductPackRules::buildPackWithModel($parsed, $facts, $sources, $variant);
                                if ((int)$built['accepted'] > 0) {
                                    $pack = $built['pack'];
                                    $degraded = false;
                                    $fallback = '';
                                    $source = 'model';
                                    $ruleOnly = false;
                                    $status = 'ok';
                                    $modelFiltered = ((int)$built['filtered'] > 0);
                                } else {
                                    $failReason = 'model_invalid_output';
                                    $modelFiltered = ((int)$built['filtered'] > 0);
                                }
                            } else {
                                $failReason = 'model_bad_json';
                            }
                        } else {
                            $failReason = (string)($res['fallback_reason'] ?? 'model_error');
                        }
                    }
                }
            }
            if ($failReason !== '' || $pack === null) {
                $degraded = true;
                $fallback = $failReason !== '' ? $failReason : 'internal_error';
                $pack = AiProductPackRules::localPack($facts, $sources, $variant);
                $source = 'rule';
                $ruleOnly = false;
                $status = 'degraded';
            }
        }

        // 3) warnings + 输出 PII 兜底扫描/脱敏
        $warnings = AiProductPackRules::buildWarnings([
            'facts' => $facts,
            'meta' => $meta,
            'missing_after' => $missingAfter,
            'params' => $pack['params'] ?? [],
            'degraded' => $degraded,
            'fallback_reason' => $fallback,
            'model_filtered' => $modelFiltered,
        ]);
        $piiOut = AiProductPackRules::scanPiiDeep(['pack' => $pack, 'warnings' => $warnings]);
        if ($piiOut) {
            $pack = AiProductPackRules::redactDeep($pack);
            $warnings = AiProductPackRules::redactDeep($warnings);
            $warnings[] = ['code' => 'pii_redacted', 'level' => 'red', 'text' => '输出含疑似个人信息，已脱敏处理，请核对后采用。'];
            $warnings = array_slice($warnings, 0, 8);
        }

        $latency = $this->elapsedMs($t0);
        $modelUsed = $attempted ? $this->model->model() : '';
        $resp = [
            'pack' => $pack,
            'warnings' => $warnings,
            'degraded' => $degraded,
            'cached' => false,
            'variant' => $variant,
            'missing_after' => $missingAfter,
            'fallback_reason' => $fallback,
            'source' => $source,
            'rule_only' => $ruleOnly,
            'disclaimer' => AiProductPackRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
            'meta' => [
                'rule_version' => AiProductPackRules::RULE_VERSION,
                'prompt_version' => AiProductPackRules::PROMPT_GEN,
                'template_version' => AiProductPackRules::TEMPLATE_VERSION,
                'model' => $modelUsed,
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'latency_ms' => $latency,
            ],
        ];

        // 4) 成功结果缓存（仅模型成功；降级/规则不缓存）
        if ($status === 'ok' && !$degraded) {
            $this->cacheSet($cacheKey, [
                'pack' => $pack,
                'warnings' => $warnings,
                'missing_after' => $missingAfter,
                'variant' => $variant,
            ]);
        }

        // 5) 审计日志（只写结构摘要；不存明文商品/商户 PII）
        $this->writeLog(self::TASK_GENERATE, $uid, $merId, $digest, [
            'status' => $status,
            'degraded_reason' => $fallback,
            'model' => $modelUsed,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'elapsed_ms' => $latency,
            'warnings_count' => count($warnings),
            'variant' => $variant,
            'result' => AiProductPackRules::logSummary($pack, $warnings, $missingAfter, $degraded, $fallback, $source, $ruleOnly),
        ]);
        return $resp;
    }

    // ================================================================ 限流 / 预算 / 缓存 / 工具
    /** 限流缓存键（供测试/清理复用） */
    public static function rateKeys(int $merId, string $task, int $variant = 0): array
    {
        $now = time();
        $win = intdiv($now, 60);
        return [
            'mer_min' => 'msd_ai_pack_rl_m' . $merId . '_' . $win,
            'mer_day' => 'msd_ai_pack_rl_d' . $merId . '_' . date('Ymd', $now),
            'task_min' => 'msd_ai_pack_rl_t' . $task . '_m' . $merId . '_' . $win,
            'var_min' => 'msd_ai_pack_rl_v_m' . $merId . '_' . $win,
            'ttl_day' => max(60, strtotime('tomorrow', $now) - $now),
        ];
    }

    /** 固定窗口限流：返回 '' 允许；否则 rate_limited / variant_rate_limited（被拒绝不累加） */
    private function rateLimit(int $merId, string $task, int $variant = 0): string
    {
        $keys = self::rateKeys($merId, $task, $variant);
        $cnt = function (string $k): int {
            try {
                return (int)Cache::get($k, 0);
            } catch (\Throwable $e) {
                return 0;
            }
        };
        $cMerMin = $cnt($keys['mer_min']);
        $cMerDay = $cnt($keys['mer_day']);
        $cTaskMin = $cnt($keys['task_min']);
        $isVariant = ($task === self::TASK_GENERATE && $variant > 0);
        $cVarMin = $isVariant ? $cnt($keys['var_min']) : 0;
        if ($cMerMin >= (int)self::LIMITS['merchant']['min']) return 'rate_limited';
        if ($cMerDay >= (int)self::LIMITS['merchant']['day']) return 'rate_limited';
        if ($cTaskMin >= (int)self::LIMITS['task']['min']) return 'rate_limited';
        if ($isVariant && $cVarMin >= (int)self::LIMITS['variant']['min']) return 'variant_rate_limited';
        try {
            Cache::set($keys['mer_min'], $cMerMin + 1, 60);
            Cache::set($keys['mer_day'], $cMerDay + 1, (int)$keys['ttl_day']);
            Cache::set($keys['task_min'], $cTaskMin + 1, 60);
            if ($isVariant) Cache::set($keys['var_min'], $cVarMin + 1, 60);
        } catch (\Throwable $e) {
            // 缓存不可用时放行（由模型/预算兜底），不阻断
        }
        return '';
    }

    /** 日预算：'' 允许；'budget_exceeded' 熔断（<=0 视为用尽） */
    private function budgetCheck(): string
    {
        $budget = (float)$this->cfg(self::CONFIG_BUDGET, '100');
        if ($budget <= 0) return 'budget_exceeded';
        $spent = 0.0;
        try {
            $spent = $this->logRepo->todayCostCny(date('Y-m-d 00:00:00'));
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
        return 'msd_ai_pack_gen_m' . $merId . '_' . $digest;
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

    private function parseJson(string $content): ?array
    {
        $text = trim($content);
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*```$/', '', (string)$text);
        $text = trim((string)$text);
        if ($text === '') return null;
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) return null;
        $json = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($json) ? $json : null;
    }

    private function elapsedMs(float $started): int
    {
        return (int)round((microtime(true) - $started) * 1000);
    }

    private function guardPayload(array $raw): void
    {
        $size = strlen((string)json_encode($raw, JSON_UNESCAPED_UNICODE));
        if ($size > self::MAX_PAYLOAD_BYTES) throw new ValidateException(AiProductPackRules::MSG_TOO_LARGE);
    }

    // ================================================================ 审计日志
    /** 只写 eb_meishida_ai_product_pack_log；不存明文商品/商户 PII；失败不影响主流程 */
    private function writeLog(string $task, int $uid, int $merId, string $hash, array $opts): void
    {
        try {
            $result = $opts['result'] ?? null;
            if (is_array($result)) {
                $result = AiProductPackRules::redactDeep($result);
                if (AiProductPackRules::scanPiiDeep($result)) $result = null;
            }
            $tokensIn = (int)($opts['tokens_in'] ?? 0);
            $tokensOut = (int)($opts['tokens_out'] ?? 0);
            $row = [
                'uid' => $uid,
                'mer_id' => $merId,
                'task' => $task,
                'status' => (string)($opts['status'] ?? 'ok'),
                'degraded_reason' => (string)($opts['degraded_reason'] ?? ''),
                'model' => (string)($opts['model'] ?? ''),
                'tokens' => $tokensIn + $tokensOut,
                'cost_cny' => $this->costEst($tokensIn, $tokensOut),
                'elapsed_ms' => (int)($opts['elapsed_ms'] ?? 0),
                'warnings_count' => (int)($opts['warnings_count'] ?? 0),
                'payload_hash' => $hash,
                'variant' => (int)($opts['variant'] ?? 0),
                'result_json' => $result,
                'create_time' => date('Y-m-d H:i:s'),
            ];
            $this->logRepo->create($row);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_pack] 日志写入失败：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
