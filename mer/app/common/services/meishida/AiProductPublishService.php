<?php
// +----------------------------------------------------------------------
// | 每食达 · 发布商品 AI（W3，1.0.267；1.0.273 扩展文案 5 框/单框优化）· 服务编排
// | 入口：POST /api/meishida/ai/product-copy（task=''|copy → 旧 3 标题/3 组卖点/1 简介；
// |       task=fields → 5 框建议；task=optimize → 单框优化；均复用本路由，不新增路由）
// |       product-category | product-spec | product-compliance
// |       GET  /api/meishida/ai/product-config
// | 边界：
// |   - 只返回候选/建议；不写商品/类目/业务表、不提交审核、不自动保存；只写 AI 日志表；
// |   - 复用 P0 AiAssistModelClient（AIOKK/DeepSeek；超时/重试/降级/usage）与 AiAssistFactsBuilder 脱敏；
// |   - 开关 msd_ai_product_publish_enabled 默认 '0'：关闭/未进灰度 → 业务拒绝 403，不调模型不写日志；
// |   - 开启后无 key / 超时 / 坏 JSON / 超预算 / 限流 → 规则+模板降级（degraded=true）；
// |   - 入参白名单 + PII 脱敏；不接收/不传图片 URL、证件图、商户名/联系人/手机号；
// |   - 限流按「商户 + 任务」；日预算按预估 token 成本（默认 ¥100/天）；缓存 TTL 600s。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\AiProductLogRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Log;

class AiProductPublishService
{
    const CONFIG_ENABLED = 'msd_ai_product_publish_enabled';
    const CONFIG_ROLLOUT = 'msd_ai_product_publish_rollout';
    const CONFIG_WHITELIST = 'msd_ai_product_publish_whitelist';
    // 注意：eb_system_config_value.config_key 为 varchar(32)；下列 key 均 ≤32 字符（勿加长）
    const CONFIG_MODEL_ENABLED = 'msd_ai_product_publish_model';
    const CONFIG_DAILY_BUDGET = 'msd_ai_product_publish_budget';
    const CONFIG_PRICE_IN = 'msd_ai_product_publish_price_in';
    const CONFIG_PRICE_OUT = 'msd_ai_product_publish_price_out';

    const CACHE_TTL = 600;
    const MAX_TOKENS = 2800;

    /** 限流（按商户 + 任务；固定窗口） */
    const LIMITS = [
        'copy' => ['min' => 5, 'day' => 40],
        'fields' => ['min' => 4, 'day' => 30],
        'optimize' => ['min' => 12, 'day' => 80],
        'category' => ['min' => 10, 'day' => 80],
        'spec' => ['min' => 10, 'day' => 80],
        'compliance' => ['min' => 8, 'day' => 60],
    ];

    /** @var AiProductLogRepository */
    private $logRepo;
    /** @var MerchantProductRepository */
    private $merchantRepo;
    /** @var AiAssistModelClient */
    private $model;

    public function __construct()
    {
        $this->logRepo = new AiProductLogRepository();
        $this->merchantRepo = new MerchantProductRepository();
        $this->model = new AiAssistModelClient();
    }

    /** 测试/演练注入模型客户端（生产不注入；用于模拟无 key/超时/5xx/坏 JSON） */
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

    // ================================================================ 开关 / 灰度 / 权限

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
            $v = (string)systemConfigNoCache(self::CONFIG_MODEL_ENABLED);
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
     * 灰度放行：白名单（uid/mer_id，支持 18 / u18 / m46）优先；未配置白名单时按 rollout 百分比（0–100）分桶。
     * 灰度建议：① enabled=1 + whitelist=测试账号（超管/运营验收商户）→ ② 清空白名单 + rollout=10 → ③ rollout=100。
     * @return array{0:bool,1:string}
     */
    private function rolloutAllowed(int $merId, int $uid): array
    {
        $wl = trim($this->cfg(self::CONFIG_WHITELIST, ''));
        if ($wl !== '') {
            $ids = preg_split('/[\s,，]+/u', $wl, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($ids as $id) {
                $id = trim((string)$id);
                if ($id === (string)$uid || $id === 'u' . $uid || $id === 'uid:' . $uid
                    || $id === (string)$merId || $id === 'm' . $merId || $id === 'mer:' . $merId) {
                    return [true, ''];
                }
            }
            return [false, 'not_in_rollout'];
        }
        $rollout = $this->cfg(self::CONFIG_ROLLOUT, '100');
        if ($rollout === '100') return [true, ''];
        $r = max(0, min(100, (int)$rollout));
        if ($r >= 100) return [true, ''];
        if ($r <= 0) return [false, 'not_in_rollout'];
        $bucket = (int)(crc32($merId . ':' . $uid) % 100);
        return [$bucket < $r, $bucket < $r ? '' : 'not_in_rollout'];
    }

    /**
     * 访问判定：商户登录态（staff 绑定）+ 总开关 + 灰度。
     * @return array{ok:bool,reason:string,mer_id:int,uid:int,model_enabled:bool}
     */
    public function access(int $uid): array
    {
        $base = ['ok' => false, 'reason' => '', 'mer_id' => 0, 'uid' => $uid, 'model_enabled' => false];
        try {
            // scope-batch（2026-12-20）：scoped 解析（多店歧义 → 本方法按「非商户员工」fail-closed 拒绝，不切到任意一家店）
            $staff = $this->merchantRepo->scopedStaffRow($uid, 0, false);
            $merId = (int)($staff['mer_id'] ?? 0);
        } catch (\Throwable $e) {
            return array_merge($base, ['reason' => 'not_merchant_staff']);
        }
        $base['mer_id'] = $merId;
        if (!$this->enabled()) {
            return array_merge($base, ['reason' => 'switch_off']);
        }
        [$allowed, $reason] = $this->rolloutAllowed($merId, $uid);
        if (!$allowed) {
            return array_merge($base, ['reason' => $reason !== '' ? $reason : 'not_in_rollout']);
        }
        return array_merge($base, ['ok' => true, 'reason' => '', 'model_enabled' => $this->modelEnabled()]);
    }

    /**
     * 拍图填参（既有链路）是否可用：旧开关 msd_ai_enabled==='1' 且视觉模型 key 可用（runtime/msd_ai_key.json 或 getenv）。
     * 旧链路逻辑不改；仅用于 config 下发 pack_enabled，前端据此决定拍图卡显隐（避免生产开关/密钥未就绪时展示不可用入口）。
     */
    public function packEnabled(): bool
    {
        try {
            if ((string)systemConfigNoCache('msd_ai_enabled') !== '1') return false;
            $ai = new MeishidaAiService();
            return (bool)$ai->enabled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * AI 填价助手开关（1.0.268；独立于 W3 发布 AI 总开关/灰度；仅用于 product-config 下发 price_assist_enabled）。
     * 读取失败按关闭处理；本方法不触发模型、不写日志。
     */
    public function priceAssistEnabled(): bool
    {
        try {
            return (string)systemConfigNoCache('msd_ai_price_assist_enabled') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 配置/开关（前端据此隐藏入口；不触发模型、不写日志） */
    public function config(int $uid): array
    {
        $access = $this->access($uid);
        // pack_enabled：既有拍图填参链路可用性（独立于 W3 新开关；非商户账号不暴露）
        $packEnabled = $access['reason'] !== 'not_merchant_staff' ? $this->packEnabled() : false;
        // price_assist_enabled：AI 填价助手开关（1.0.268；独立于 W3 enabled；非商户账号不暴露）
        $priceAssistEnabled = (int)$access['mer_id'] > 0 ? $this->priceAssistEnabled() : false;
        return [
            'enabled' => (bool)$access['ok'],
            'reason' => (string)$access['reason'],
            'model_enabled' => (bool)$access['model_enabled'],
            'pack_enabled' => $packEnabled,
            'price_assist_enabled' => $priceAssistEnabled,
            'disclaimer' => AiProductRules::DISCLAIMER,
            'compliance_disclaimer' => AiProductRules::COMPLIANCE_DISCLAIMER,
            'rule_version' => AiProductRules::RULE_VERSION,
            'prompt_version' => AiProductRules::PROMPT_COPY,
            'prompt_version_fields' => AiProductRules::PROMPT_COPY_FIELDS,
            'prompt_version_optimize' => AiProductRules::PROMPT_COPY_OPTIMIZE,
            'limits' => self::LIMITS,
        ];
    }

    // ================================================================ 1) 文案（旧任务 copy / 1.0.273 fields / optimize）

    /** product-copy 任务分发：''/copy=旧行为；fields=5 框建议；optimize=单框优化；未知 task 抛 ValidateException */
    public function productCopy(int $uid, array $raw): array
    {
        $task = $this->resolveCopyTask($raw);
        if ($task === 'fields') return $this->productCopyFields($uid, $raw);
        if ($task === 'optimize') return $this->productCopyOptimize($uid, $raw);
        if ($task === 'unknown') {
            $t = $raw['task'] ?? '';
            $shown = is_scalar($t) ? mb_substr(trim((string)$t), 0, 24) : '';
            throw new ValidateException('不支持的任务类型' . ($shown !== '' ? '：' . $shown : '') . '（task 仅支持 copy / fields / optimize）');
        }
        return $this->productCopyLegacy($uid, $raw);
    }

    /** 解析 product-copy 的 task（兼容 1.0.273 清单中的 generate5 / optimize_field 别名） */
    private function resolveCopyTask(array $raw): string
    {
        $t = $raw['task'] ?? '';
        if (!is_scalar($t)) return 'unknown';
        $t = strtolower(trim((string)$t));
        $t = str_replace(['-', ' '], '_', $t);
        if ($t === '' || $t === 'copy' || $t === 'legacy') return 'copy';
        if (in_array($t, ['fields', 'generate5', 'generate_5', 'copy_fields', 'fields5'], true)) return 'fields';
        if (in_array($t, ['optimize', 'optimize_field', 'optimize_fields', 'optimize_fields_v2'], true)) return 'optimize';
        return 'unknown';
    }

    /** 旧文案任务（1.0.267/1.0.272 行为与响应结构保持不变） */
    private function productCopyLegacy(int $uid, array $raw): array
    {
        $access = $this->access($uid);
        if (!$access['ok']) return ['__deny' => $access['reason']];

        $in = $this->normalizeCopyInput($raw);
        if ($in['title'] === '' && $in['spec_text'] === '' && $in['origin'] === '' && $in['selling_points'] === ''
            && $in['prompt'] === '' && $in['brand'] === '' && $in['net_content'] === '' && $in['shelf_life'] === ''
            && $in['storage'] === '' && $in['package'] === '') {
            throw new ValidateException('请先填写商品名称或规格/产地，再生成文案');
        }
        $refresh = !empty($raw['refresh']);
        $variant = max(0, min(20, (int)($raw['variant'] ?? 0)));
        $t0 = microtime(true);
        $digest = $this->digest('copy', $in);
        $cacheKey = 'msd_ai_prod_copy_' . $digest;

        if (!$refresh) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;
                $cached['source'] = 'cache';
                $latency = $this->elapsedMs($t0);
                $this->writeLog('copy', $access, $digest, $cached, [
                    'is_cached' => 1, 'latency_ms' => $latency, 'tokens_in' => 0, 'tokens_out' => 0,
                    'input_meta' => $this->copyInputMeta($in, $variant), 'source' => 'cache',
                ]);
                return $cached;
            }
        }

        $rl = $this->rateLimit($access['mer_id'], 'copy');
        if ($rl !== '') {
            $data = $this->copyLocalResult($in, $variant, $rl);
            $this->writeLog('copy', $access, $digest, $data, [
                'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
                'input_meta' => $this->copyInputMeta($in, $variant),
            ]);
            return $data;
        }

        $degraded = true;
        $reason = '';
        $source = 'rule';
        $tokensIn = 0;
        $tokensOut = 0;
        $san = null;

        if (!$this->modelEnabled()) {
            $reason = 'model_off';
        } elseif (!$this->model->configured()) {
            $reason = 'no_key';
        } else {
            $budget = $this->budgetCheck();
            if ($budget !== '') {
                $reason = $budget;
            } else {
                $payload = AiProductRules::copyUserPayload($this->redactCopyInput($in), $variant);
                $pii = AiAssistFactsBuilder::scanPii((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
                if ($pii) {
                    $reason = 'payload_unsafe';
                } else {
                    $messages = [
                        ['role' => 'system', 'content' => AiProductRules::copySystemPrompt()],
                        ['role' => 'user', 'content' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE)],
                    ];
                    $res = $this->model->chat($messages);
                    $tokensIn = (int)($res['tokens_in'] ?? 0);
                    $tokensOut = (int)($res['tokens_out'] ?? 0);
                    if (!empty($res['ok'])) {
                        $parsed = $this->parseJson((string)($res['content'] ?? ''));
                        if (is_array($parsed) && isset($parsed['copy']) && is_array($parsed['copy'])) $parsed = $parsed['copy'];
                        if (is_array($parsed)
                            && (isset($parsed['titles']) || isset($parsed['title_versions']))
                            && (isset($parsed['selling_points']) || isset($parsed['points']))) {
                            $san = AiProductRules::sanitizeCopy($parsed, $in, $variant);
                            $degraded = false;
                            $reason = '';
                            $source = 'model';
                        } else {
                            $reason = 'model_bad_json';
                        }
                    } else {
                        $reason = (string)($res['fallback_reason'] ?? 'model_error');
                    }
                }
            }
        }
        if ($degraded || $san === null) {
            $san = AiProductRules::sanitizeCopy([], $in, $variant);
        }

        $data = [
            'titles' => $san['titles'],
            'selling_points' => $san['selling_points'],
            'description' => $san['description'],
            'warnings' => $san['warnings'],
            'degraded' => $degraded,
            'cached' => false,
            'fallback_reason' => $reason,
            'source' => $source,
            'disclaimer' => AiProductRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        if (!$degraded) $this->cacheSet($cacheKey, $data);

        $this->writeLog('copy', $access, $digest, $data, [
            'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
            'input_meta' => $this->copyInputMeta($in, $variant),
        ]);
        return $data;
    }

    private function copyLocalResult(array $in, int $variant, string $reason): array
    {
        $san = AiProductRules::sanitizeCopy([], $in, $variant);
        return [
            'titles' => $san['titles'],
            'selling_points' => $san['selling_points'],
            'description' => $san['description'],
            'warnings' => $san['warnings'],
            'degraded' => true,
            'cached' => false,
            'fallback_reason' => $reason,
            'source' => 'rule',
            'disclaimer' => AiProductRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ================================================================ 1b) 文案 5 框建议（1.0.273）

    /**
     * POST /api/meishida/ai/product-copy  task=fields
     * 入参：商品上下文（title/category/spec_text/origin/shelf_life/brand/net_content/storage/package/unit/
     *      selling_points/prompt；refresh/variant）；返回 5 框建议（content/store_info/advantage/fit_store/recommend）。
     * 复用 access/rateLimit/cache/writeLog/模型网关/脱敏/过滤；AI 失败/限流/未启 → 本地模板 fallback，不抛 500。
     */
    public function productCopyFields(int $uid, array $raw): array
    {
        $access = $this->access($uid);
        if (!$access['ok']) return ['__deny' => $access['reason']];

        $in = $this->normalizeCopyInput($raw);
        if (!$this->hasCopyContext($in)) {
            throw new ValidateException('请先填写商品名称或规格/产地，再生成文案建议');
        }
        $refresh = !empty($raw['refresh']);
        $variant = max(0, min(20, (int)($raw['variant'] ?? 0)));
        $t0 = microtime(true);
        $digest = $this->digest('fields', array_merge($in, ['variant' => $variant]));
        $cacheKey = 'msd_ai_prod_fields_' . $digest;

        if (!$refresh) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;
                $cached['source'] = 'cache';
                $cached['note'] = $this->fieldsNote('cache');
                $this->writeLog('fields', $access, $digest, $cached, [
                    'is_cached' => 1, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
                    'input_meta' => $this->copyInputMeta($in, $variant), 'source' => 'cache',
                ]);
                return $cached;
            }
        }

        $rl = $this->rateLimit($access['mer_id'], 'fields');
        if ($rl !== '') {
            $data = $this->fieldsLocalResult($in, $variant, $rl);
            $this->writeLog('fields', $access, $digest, $data, [
                'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
                'input_meta' => $this->copyInputMeta($in, $variant), 'source' => 'rule',
            ]);
            return $data;
        }

        $degraded = true;
        $reason = '';
        $source = 'rule';
        $tokensIn = 0;
        $tokensOut = 0;
        $san = null;

        if (!$this->modelEnabled()) {
            $reason = 'model_off';
        } elseif (!$this->model->configured()) {
            $reason = 'no_key';
        } else {
            $budget = $this->budgetCheck();
            if ($budget !== '') {
                $reason = $budget;
            } else {
                $payload = AiProductRules::fieldsUserPayload($this->redactCopyInput($in), $variant);
                $pii = AiAssistFactsBuilder::scanPii((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
                if ($pii) {
                    $reason = 'payload_unsafe';
                } else {
                    $messages = [
                        ['role' => 'system', 'content' => AiProductRules::fieldsSystemPrompt()],
                        ['role' => 'user', 'content' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE)],
                    ];
                    $res = $this->model->chat($messages);
                    $tokensIn = (int)($res['tokens_in'] ?? 0);
                    $tokensOut = (int)($res['tokens_out'] ?? 0);
                    if (!empty($res['ok'])) {
                        $parsed = $this->parseJson((string)($res['content'] ?? ''));
                        $rawFields = null;
                        if (is_array($parsed)) {
                            if (isset($parsed['fields']) && is_array($parsed['fields'])) {
                                $rawFields = $parsed['fields'];
                            } elseif (isset($parsed['content']) || isset($parsed['store_info']) || isset($parsed['advantage'])
                                || isset($parsed['fit_store']) || isset($parsed['recommend'])) {
                                $rawFields = $parsed;
                            }
                        }
                        if ($rawFields !== null) {
                            $san = AiProductRules::sanitizeFields(['fields' => $rawFields], $in, $variant);
                            if (!empty($san['used_local'])) {
                                // 模型输出部分/全部不可用 → 按 fallback 记账（source 标识 rule）
                                $degraded = true;
                                $reason = 'model_output_filtered';
                                $source = 'rule';
                            } else {
                                $degraded = false;
                                $reason = '';
                                $source = 'model';
                            }
                        } else {
                            $reason = 'model_bad_json';
                        }
                    } else {
                        $reason = (string)($res['fallback_reason'] ?? 'model_error');
                    }
                }
            }
        }
        // 仅当模型未产出可用结构时走纯本地模板；filtered 部分回退时保留 sanitize 结果与 warnings
        if ($san === null) {
            $san = AiProductRules::sanitizeFields([], $in, $variant);
        }

        $data = [
            'fields' => $san['fields'],
            'source' => $source,
            'note' => $this->fieldsNote($source),
            'warnings' => $san['warnings'],
            'degraded' => $degraded,
            'cached' => false,
            'fallback_reason' => $reason,
            'disclaimer' => AiProductRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
            'prompt_version' => AiProductRules::PROMPT_COPY_FIELDS,
            'limits' => AiProductRules::FIELD_LIMITS,
        ];
        if (!$degraded) $this->cacheSet($cacheKey, $data);

        $this->writeLog('fields', $access, $digest, $data, [
            'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
            'input_meta' => $this->copyInputMeta($in, $variant),
        ]);
        return $data;
    }

    private function hasCopyContext(array $in): bool
    {
        foreach (['title', 'spec_text', 'origin', 'selling_points', 'prompt', 'brand', 'net_content', 'shelf_life', 'storage', 'exec_standard', 'package'] as $k) {
            if (trim((string)($in[$k] ?? '')) !== '') return true;
        }
        return false;
    }

    private function fieldsNote(string $source): string
    {
        if ($source === 'rule') {
            return 'AI 暂不可用，已使用本地模板生成建议（仅使用已填商品信息，不编造规格/产地/资质/销量）；可改可撤销，不自动保存/提交。';
        }
        if ($source === 'cache') {
            return 'AI 建议（缓存结果）：仅使用已填商品信息，可改可撤销，不自动保存/提交。';
        }
        return 'AI 建议：仅使用已填商品信息，不编造规格/产地/资质/销量；可改可撤销，不自动保存/提交。';
    }

    private function fieldsLocalResult(array $in, int $variant, string $reason): array
    {
        $san = AiProductRules::sanitizeFields([], $in, $variant);
        return [
            'fields' => $san['fields'],
            'source' => 'rule',
            'note' => $this->fieldsNote('rule'),
            'warnings' => $san['warnings'],
            'degraded' => true,
            'cached' => false,
            'fallback_reason' => $reason,
            'disclaimer' => AiProductRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
            'prompt_version' => AiProductRules::PROMPT_COPY_FIELDS,
            'limits' => AiProductRules::FIELD_LIMITS,
        ];
    }

    // ================================================================ 1c) 单框优化（1.0.273）

    /**
     * POST /api/meishida/ai/product-copy  task=optimize
     * 入参：{field: content|store_info|advantage|fit_store|recommend, text, ...商品上下文}; 返回 {field, original, optimized, points, source}。
     * 空文本/非法 field → ValidateException（业务 400 可读错误）；AI 失败/限流/未启 → 本地规则 fallback，不抛 500。
     */
    public function productCopyOptimize(int $uid, array $raw): array
    {
        $access = $this->access($uid);
        if (!$access['ok']) return ['__deny' => $access['reason']];

        $opt = $this->normalizeOptimizeInput($raw);
        $field = $opt['field'];
        $text = $opt['text'];
        $in = $opt['in'];
        $variant = $opt['variant'];
        $max = AiProductRules::FIELD_LIMITS[$field];
        $refresh = !empty($raw['refresh']);
        $t0 = microtime(true);
        $digest = $this->digest('optimize', [
            'field' => $field,
            'text' => $text,
            'variant' => $variant,
            'ctx' => $in,
        ]);
        $cacheKey = 'msd_ai_prod_optimize_' . $digest;

        if (!$refresh) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;
                $cached['source'] = 'cache';
                $this->writeLog('optimize', $access, $digest, $cached, [
                    'is_cached' => 1, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
                    'input_meta' => $this->optimizeInputMeta($field, $text, $in), 'source' => 'cache',
                ]);
                return $cached;
            }
        }

        $rl = $this->rateLimit($access['mer_id'], 'optimize');
        if ($rl !== '') {
            $data = $this->optimizeLocalResult($field, $text, $in, $variant, $rl);
            $this->writeLog('optimize', $access, $digest, $data, [
                'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
                'input_meta' => $this->optimizeInputMeta($field, $text, $in), 'source' => 'rule',
            ]);
            return $data;
        }

        $degraded = true;
        $reason = '';
        $source = 'rule';
        $tokensIn = 0;
        $tokensOut = 0;
        $san = null;

        if (!$this->modelEnabled()) {
            $reason = 'model_off';
        } elseif (!$this->model->configured()) {
            $reason = 'no_key';
        } else {
            $budget = $this->budgetCheck();
            if ($budget !== '') {
                $reason = $budget;
            } else {
                $redactedIn = $this->redactCopyInput($in);
                $redactedText = AiAssistFactsBuilder::redactText($text);
                $payload = AiProductRules::optimizeUserPayload($field, $redactedText, $redactedIn, $max);
                $pii = AiAssistFactsBuilder::scanPii((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
                if ($pii) {
                    $reason = 'payload_unsafe';
                } else {
                    $messages = [
                        ['role' => 'system', 'content' => AiProductRules::optimizeSystemPrompt()],
                        ['role' => 'user', 'content' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE)],
                    ];
                    $res = $this->model->chat($messages);
                    $tokensIn = (int)($res['tokens_in'] ?? 0);
                    $tokensOut = (int)($res['tokens_out'] ?? 0);
                    if (!empty($res['ok'])) {
                        $parsed = $this->parseJson((string)($res['content'] ?? ''));
                        $rawOpt = is_array($parsed) ? ($parsed['optimized'] ?? $parsed['text'] ?? $parsed['result'] ?? null) : null;
                        $hasOpt = $rawOpt !== null && ((is_array($rawOpt) && !empty($rawOpt)) || (is_scalar($rawOpt) && trim((string)$rawOpt) !== ''));
                        if (is_array($parsed) && $hasOpt) {
                            $san = AiProductRules::sanitizeOptimize($parsed, $field, $text, $in, $variant);
                            if (!empty($san['used_local'])) {
                                $degraded = true;
                                $reason = 'model_output_filtered';
                                $source = 'rule';
                            } else {
                                $degraded = false;
                                $reason = '';
                                $source = 'model';
                            }
                        } else {
                            $reason = 'model_bad_json';
                        }
                    } else {
                        $reason = (string)($res['fallback_reason'] ?? 'model_error');
                    }
                }
            }
        }
        // 仅当模型未产出可用结构时走纯本地规则；模型输出被过滤/事实校验回退时保留 sanitize 结果与 warnings
        if ($san === null) {
            $san = AiProductRules::sanitizeOptimize([], $field, $text, $in, $variant);
        }

        $data = [
            'field' => $field,
            'original' => $text,
            'optimized' => $san['optimized'],
            'points' => $san['points'],
            'source' => $source,
            'warnings' => $san['warnings'],
            'degraded' => $degraded,
            'cached' => false,
            'fallback_reason' => $reason,
            'disclaimer' => AiProductRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
            'max_chars' => $max,
            'prompt_version' => AiProductRules::PROMPT_COPY_OPTIMIZE,
        ];
        if (!$degraded) $this->cacheSet($cacheKey, $data);

        $this->writeLog('optimize', $access, $digest, $data, [
            'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
            'input_meta' => $this->optimizeInputMeta($field, $text, $in),
        ]);
        return $data;
    }

    /** 单框优化入参归一（field 白名单/别名 + text 必填 + 商品上下文 + 5 框上下文） */
    private function normalizeOptimizeInput(array $raw): array
    {
        $fieldRaw = $raw['field'] ?? '';
        $field = AiProductRules::normalizeFieldKey($fieldRaw);
        if ($field === '') {
            $shown = is_scalar($fieldRaw) ? mb_substr(trim((string)$fieldRaw), 0, 24) : '';
            throw new ValidateException('不支持优化的字段' . ($shown !== '' ? '：' . $shown : '')
                . '（仅支持 content / store_info / advantage / fit_store / recommend）');
        }
        $rawText = $raw['text'] ?? '';
        if (is_array($rawText)) {
            $rawText = implode("\n", array_map(function ($x) {
                return is_scalar($x) ? (string)$x : '';
            }, $rawText));
        }
        $text = str_replace(["\r\n", "\r"], "\n", (string)$rawText);
        $text = trim(mb_substr($text, 0, 4000));
        if ($text === '') {
            throw new ValidateException('请先填写要优化的内容，再使用 AI 优化');
        }
        $in = $this->normalizeCopyInput($raw);
        foreach (AiProductRules::FIELD_KEYS as $k) {
            $v = $this->str($raw, $k, AiProductRules::FIELD_LIMITS[$k]);
            if ($v !== '') $in[$k] = $v;
        }
        $variant = max(0, min(20, (int)($raw['variant'] ?? 0)));
        return ['field' => $field, 'text' => $text, 'in' => $in, 'variant' => $variant];
    }

    private function optimizeLocalResult(string $field, string $text, array $in, int $variant, string $reason): array
    {
        $san = AiProductRules::sanitizeOptimize([], $field, $text, $in, $variant);
        return [
            'field' => $field,
            'original' => $text,
            'optimized' => $san['optimized'],
            'points' => $san['points'],
            'source' => 'rule',
            'warnings' => $san['warnings'],
            'degraded' => true,
            'cached' => false,
            'fallback_reason' => $reason,
            'disclaimer' => AiProductRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
            'max_chars' => AiProductRules::FIELD_LIMITS[$field],
            'prompt_version' => AiProductRules::PROMPT_COPY_OPTIMIZE,
        ];
    }

    private function optimizeInputMeta(string $field, string $text, array $in): array
    {
        $hasCtx = false;
        foreach (AiProductRules::FIELD_KEYS as $k) {
            if (trim((string)($in[$k] ?? '')) !== '') {
                $hasCtx = true;
                break;
            }
        }
        return [
            'field' => $field,
            'text_len' => mb_strlen($text),
            'has_title' => trim((string)($in['title'] ?? '')) !== '' ? 1 : 0,
            'has_context' => $hasCtx ? 1 : 0,
        ];
    }

    // ================================================================ 2) 类目推荐

    public function productCategory(int $uid, array $raw): array
    {
        $access = $this->access($uid);
        if (!$access['ok']) return ['__deny' => $access['reason']];

        $in = $this->normalizeCategoryInput($raw);
        if ($in['title'] === '' && $in['spec_text'] === '' && $in['package'] === '') {
            throw new ValidateException('请先填写商品名称，再推荐类目');
        }
        $refresh = !empty($raw['refresh']);
        $t0 = microtime(true);
        $digest = $this->digest('category', $in);
        $cacheKey = 'msd_ai_prod_category_' . $digest;

        if (!$refresh) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;
                $cached['source'] = 'cache';
                $this->writeLog('category', $access, $digest, $cached, [
                    'is_cached' => 1, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
                    'input_meta' => ['title_len' => mb_strlen($in['title']), 'has_spec' => $in['spec_text'] !== '' ? 1 : 0], 'source' => 'cache',
                ]);
                return $cached;
            }
        }

        $rules = AiProductRules::matchCategories($in['title'], $in['spec_text'], $in['package'], 3, true);
        $fallbackUsed = false;
        if (!$rules) {
            $rules = [AiProductRules::fallbackCategoryCandidate()];
            $fallbackUsed = true;
        }
        $needModel = (bool)($rules[0]['low'] ?? true);

        $degraded = false;
        $reason = '';
        $source = 'rule';
        $tokensIn = 0;
        $tokensOut = 0;

        if ($needModel) {
            $rl = $this->rateLimit($access['mer_id'], 'category');
            if ($rl !== '') {
                $degraded = true;
                $reason = $rl;
            } elseif (!$this->modelEnabled()) {
                $degraded = false;
                $reason = '';
            } elseif (!$this->model->configured()) {
                $degraded = true;
                $reason = 'no_key';
            } else {
                $budget = $this->budgetCheck();
                if ($budget !== '') {
                    $degraded = true;
                    $reason = $budget;
                } else {
                    $payload = AiAssistFactsBuilder::redactDeep(AiProductRules::categoryUserPayload($this->redactTexts($in)));
                    $pii = AiAssistFactsBuilder::scanPii((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
                    if ($pii) {
                        $degraded = true;
                        $reason = 'payload_unsafe';
                    } else {
                        $messages = [
                            ['role' => 'system', 'content' => AiProductRules::categorySystemPrompt()],
                            ['role' => 'user', 'content' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE)],
                        ];
                        $res = $this->model->chat($messages);
                        $tokensIn = (int)($res['tokens_in'] ?? 0);
                        $tokensOut = (int)($res['tokens_out'] ?? 0);
                        if (!empty($res['ok'])) {
                            $parsed = $this->parseJson((string)($res['content'] ?? ''));
                            $cands = is_array($parsed['candidates'] ?? null) ? $parsed['candidates'] : (is_array($parsed) && isset($parsed[0]) ? $parsed : []);
                            if (is_array($cands) && $cands) {
                                $merged = AiProductRules::mergeModelCategories($rules, $cands, 3);
                                if ($merged) {
                                    $rules = $merged;
                                    $degraded = false;
                                    $reason = '';
                                    $source = 'model';
                                    $fallbackUsed = false;
                                } else {
                                    $degraded = true;
                                    $reason = 'model_bad_json';
                                }
                            } else {
                                // 模型没有更优建议：保留规则结果（不视为降级）
                                $degraded = false;
                                $reason = '';
                                $source = 'model';
                            }
                        } else {
                            $degraded = true;
                            $reason = (string)($res['fallback_reason'] ?? 'model_error');
                        }
                    }
                }
            }
        }

        $warnings = [];
        $top = $rules[0] ?? null;
        if (!$top || (strpos((string)$top['code'], '99') === 0 && $fallbackUsed)) {
            $warnings[] = '未能自动识别类目，请人工选择';
        } elseif (!empty($top['low'])) {
            $warnings[] = '类目推荐置信度偏低，请人工确认';
        }

        $data = [
            'candidates' => array_values($rules),
            'warnings' => $warnings,
            'degraded' => $degraded,
            'cached' => false,
            'fallback_reason' => $reason,
            'source' => $source,
            'disclaimer' => AiProductRules::DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        if (!$degraded) $this->cacheSet($cacheKey, $data);

        $this->writeLog('category', $access, $digest, $data, [
            'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
            'input_meta' => ['title_len' => mb_strlen($in['title']), 'has_spec' => $in['spec_text'] !== '' ? 1 : 0, 'model_assisted' => $source === 'model' ? 1 : 0],
        ]);
        return $data;
    }

    // ================================================================ 3) 规格模板

    public function productSpec(int $uid, array $raw): array
    {
        $access = $this->access($uid);
        if (!$access['ok']) return ['__deny' => $access['reason']];

        $in = $this->normalizeSpecInput($raw);
        $t0 = microtime(true);
        $digest = $this->digest('spec', $in);
        $templates = AiProductRules::specTemplates($in['category_code'], $in['title']);
        $degraded = false;
        $reason = '';
        $rl = $this->rateLimit($access['mer_id'], 'spec');
        if ($rl !== '') {
            $degraded = true;
            $reason = $rl;
        }
        $data = [
            'templates' => $templates,
            'degraded' => $degraded,
            'cached' => false,
            'fallback_reason' => $reason,
            'source' => 'rule',
            'disclaimer' => '常用规格为规则模板，点选后才填入；不覆盖已有价格/成本/库存。',
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        $this->writeLog('spec', $access, $digest, $data, [
            'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
            'input_meta' => ['has_category' => $in['category_code'] !== '' ? 1 : 0, 'title_len' => mb_strlen($in['title']), 'template_count' => count($templates)],
        ]);
        return $data;
    }

    // ================================================================ 4) 合规预检

    public function productCompliance(int $uid, array $raw): array
    {
        $access = $this->access($uid);
        if (!$access['ok']) return ['__deny' => $access['reason']];

        $in = $this->normalizeComplianceInput($raw);
        $refresh = !empty($raw['refresh']);
        $t0 = microtime(true);
        $digest = $this->digest('compliance', $in);
        $cacheKey = 'msd_ai_prod_compliance_' . $digest;

        if (!$refresh) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;
                $cached['source'] = 'cache';
                $counts = $cached['counts'] ?? ['red' => 0, 'yellow' => 0, 'green' => 0];
                $this->writeLog('compliance', $access, $digest, $cached, [
                    'is_cached' => 1, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => 0, 'tokens_out' => 0,
                    'input_meta' => $this->complianceInputMeta($in, $counts),
                    'warnings_count' => (int)$counts['red'] + (int)$counts['yellow'], 'source' => 'cache',
                ]);
                return $cached;
            }
        }

        $rule = AiProductRules::checkCompliance($in);
        $degraded = false;
        $reason = '';
        $source = 'rule';
        $tokensIn = 0;
        $tokensOut = 0;
        $modelPolished = false;
        $hasIssue = ((int)$rule['counts']['red'] + (int)$rule['counts']['yellow']) > 0;

        if ($hasIssue) {
            $rl = $this->rateLimit($access['mer_id'], 'compliance');
            if ($rl !== '') {
                $degraded = true;
                $reason = $rl;
            } elseif (!$this->modelEnabled()) {
                // 模型由配置关闭：规则为主，不视为降级
                $degraded = false;
            } elseif (!$this->model->configured()) {
                $degraded = true;
                $reason = 'no_key';
            } else {
                $budget = $this->budgetCheck();
                if ($budget !== '') {
                    $degraded = true;
                    $reason = $budget;
                } else {
                    $rawPayload = AiProductRules::complianceUserPayload($in, $rule);
                    $payload = AiAssistFactsBuilder::redactDeep($rawPayload);
                    $pii = AiAssistFactsBuilder::scanPii((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
                    if ($pii) {
                        $degraded = true;
                        $reason = 'payload_unsafe';
                    } else {
                        $messages = [
                            ['role' => 'system', 'content' => AiProductRules::complianceSystemPrompt()],
                            ['role' => 'user', 'content' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE)],
                        ];
                        $res = $this->model->chat($messages);
                        $tokensIn = (int)($res['tokens_in'] ?? 0);
                        $tokensOut = (int)($res['tokens_out'] ?? 0);
                        if (!empty($res['ok'])) {
                            $parsed = $this->parseJson((string)($res['content'] ?? ''));
                            if (is_array($parsed)) {
                                $rule = AiProductRules::applyCompliancePolish($rule, $parsed);
                                $modelPolished = !empty($rule['model_polished']);
                                $degraded = false;
                                $reason = '';
                                $source = 'model';
                            } else {
                                $degraded = true;
                                $reason = 'model_bad_json';
                            }
                        } else {
                            $degraded = true;
                            $reason = (string)($res['fallback_reason'] ?? 'model_error');
                        }
                    }
                }
            }
        }

        $data = [
            'summary' => $rule['summary'],
            'score' => $rule['score'],
            'items' => $rule['items'],
            'counts' => $rule['counts'],
            'all_pass' => $rule['all_pass'],
            'model_polished' => $modelPolished,
            'degraded' => $degraded,
            'cached' => false,
            'fallback_reason' => $reason,
            'source' => $source,
            'disclaimer' => AiProductRules::COMPLIANCE_DISCLAIMER,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        if (!$degraded) $this->cacheSet($cacheKey, $data);

        $this->writeLog('compliance', $access, $digest, $data, [
            'is_cached' => 0, 'latency_ms' => $this->elapsedMs($t0), 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
            'input_meta' => $this->complianceInputMeta($in, $rule['counts']),
            'warnings_count' => (int)$rule['counts']['red'] + (int)$rule['counts']['yellow'],
        ]);
        return $data;
    }

    // ================================================================ 输入归一化（白名单 + 长度上限；不接收图片 URL/联系人）

    private function str($raw, string $key, int $max): string
    {
        $v = $raw[$key] ?? '';
        if (is_array($v) || is_object($v)) return '';
        $v = trim((string)$v);
        return mb_substr($v, 0, $max);
    }

    private function normalizeCopyInput(array $raw): array
    {
        return [
            'title' => $this->str($raw, 'title', 80),
            'category' => $this->str($raw, 'category', 80),
            'spec_text' => $this->str($raw, 'spec_text', 120),
            'origin' => $this->str($raw, 'origin', 64),
            'selling_points' => $this->str($raw, 'selling_points', 255),
            'prompt' => $this->str($raw, 'prompt', 120),
            'brand' => $this->str($raw, 'brand', 64),
            'net_content' => $this->str($raw, 'net_content', 64),
            'shelf_life' => $this->str($raw, 'shelf_life', 64),
            'storage' => $this->str($raw, 'storage', 64) !== '' ? $this->str($raw, 'storage', 64) : $this->str($raw, 'storage_temp', 64),
            'exec_standard' => $this->str($raw, 'exec_standard', 64),
            'package' => $this->str($raw, 'package', 64),
            'unit' => $this->str($raw, 'unit', 8),
        ];
    }

    private function normalizeCategoryInput(array $raw): array
    {
        return [
            'title' => $this->str($raw, 'title', 120),
            'spec_text' => $this->str($raw, 'spec_text', 160),
            'package' => $this->str($raw, 'package', 64),
        ];
    }

    private function normalizeSpecInput(array $raw): array
    {
        $code = $this->str($raw, 'category_code', 8);
        if ($code !== '' && !preg_match('/^\d{2,8}$/', $code)) $code = '';
        return [
            'category_code' => $code,
            'title' => $this->str($raw, 'title', 120),
        ];
    }

    private function normalizeComplianceInput(array $raw): array
    {
        $in = [
            'title' => $this->str($raw, 'title', 80),
            'category_code' => $this->str($raw, 'category_code', 8),
            'category_name' => $this->str($raw, 'category_name', 40),
            'category_id' => max(0, (int)($raw['category_id'] ?? 0)),
            'spec_text' => $this->str($raw, 'spec_text', 160),
            'net_content' => $this->str($raw, 'net_content', 64),
            'shelf_life' => $this->str($raw, 'shelf_life', 64),
            'storage' => $this->str($raw, 'storage', 64) !== '' ? $this->str($raw, 'storage', 64) : $this->str($raw, 'storage_temp', 64),
            'exec_standard' => $this->str($raw, 'exec_standard', 64),
            'origin' => $this->str($raw, 'origin', 64),
            'manufacturer' => $this->str($raw, 'manufacturer', 128),
            'sc' => $this->str($raw, 'sc', 64),
            'package' => $this->str($raw, 'package', 64),
            'unit' => $this->str($raw, 'unit', 8),
            'store_info' => $this->str($raw, 'store_info', 255),
            'content_text' => $this->str($raw, 'content_text', 2000),
            'ingredients' => $this->str($raw, 'ingredients', 500),
            'price' => '',
        ];
        $p = $raw['price'] ?? '';
        if (is_numeric($p)) {
            $in['price'] = (string)(0 + $p);
        } elseif (is_scalar($p)) {
            $in['price'] = mb_substr(trim((string)$p), 0, 16);
        }
        if (array_key_exists('images_count', $raw) && is_numeric($raw['images_count'])) {
            $in['images_count'] = max(0, min(10, (int)$raw['images_count']));
        }
        // images_meta：只收纯元数据（idx/w/h/hasText/white/stitched）；任何 URL/额外字段一律丢弃
        $metas = [];
        $rawMeta = $raw['images_meta'] ?? null;
        if (is_array($rawMeta)) {
            foreach (array_slice($rawMeta, 0, 8) as $m) {
                if (!is_array($m)) continue;
                $item = [
                    'idx' => max(0, min(9, (int)($m['idx'] ?? 0))),
                    'w' => max(0, min(20000, (int)($m['w'] ?? 0))),
                    'h' => max(0, min(20000, (int)($m['h'] ?? 0))),
                ];
                if (array_key_exists('hasText', $m)) $item['hasText'] = (bool)$m['hasText'];
                if (array_key_exists('white', $m)) $item['white'] = (bool)$m['white'];
                if (array_key_exists('stitched', $m)) $item['stitched'] = (bool)$m['stitched'];
                $metas[] = $item;
            }
        }
        $in['images_meta'] = $metas;
        if (array_key_exists('has_packaging_image', $raw)) $in['has_packaging_image'] = (bool)$raw['has_packaging_image'];
        if (array_key_exists('is_import', $raw)) $in['is_import'] = (int)$raw['is_import'] === 1 ? 1 : 0;
        if (array_key_exists('import_docs_count', $raw)) $in['import_docs_count'] = max(0, min(20, (int)$raw['import_docs_count']));
        return $in;
    }

    // ================================================================ 脱敏 / 摘要

    /** 递归文本脱敏（只用于模型入参与日志；规则判断仍用原文） */
    private function redactTexts(array $in): array
    {
        foreach ($in as $k => $v) {
            if (is_string($v)) $in[$k] = AiAssistFactsBuilder::redactText($v);
            elseif (is_array($v)) $in[$k] = $this->redactTexts($v);
        }
        return $in;
    }

    private function redactCopyInput(array $in): array
    {
        $out = $this->redactTexts($in);
        return $out;
    }

    private function digest(string $task, array $in): string
    {
        return substr(hash('sha256', $task . '|' . json_encode($in, JSON_UNESCAPED_UNICODE)), 0, 32);
    }

    private function copyInputMeta(array $in, int $variant): array
    {
        return [
            'title_len' => mb_strlen($in['title']),
            'has_spec' => $in['spec_text'] !== '' ? 1 : 0,
            'has_origin' => $in['origin'] !== '' ? 1 : 0,
            'has_prompt' => $in['prompt'] !== '' ? 1 : 0,
            'variant' => $variant,
        ];
    }

    private function complianceInputMeta(array $in, array $counts): array
    {
        return [
            'title_len' => mb_strlen($in['title']),
            'has_category' => $in['category_code'] !== '' || $in['category_name'] !== '' || (int)$in['category_id'] > 0 ? 1 : 0,
            'images_count' => $in['images_count'] ?? -1,
            'images_meta_count' => count($in['images_meta'] ?? []),
            'has_price' => (string)($in['price'] ?? '') !== '' ? 1 : 0,
            'red' => (int)($counts['red'] ?? 0),
            'yellow' => (int)($counts['yellow'] ?? 0),
            'green' => (int)($counts['green'] ?? 0),
        ];
    }

    // ================================================================ 模型调用辅助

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

    /** 日预算（默认 ¥100/天；按预估 token 成本累计；<=0 视为熔断） */
    private function budgetCheck(): string
    {
        $budget = (float)$this->cfg(self::CONFIG_DAILY_BUDGET, '100');
        if ($budget <= 0) return 'budget_exceeded';
        $spent = $this->logRepo->todayCostEst(date('Y-m-d 00:00:00'));
        if ($spent >= $budget) return 'budget_exceeded';
        return '';
    }

    private function costEst(int $tokensIn, int $tokensOut): float
    {
        $pin = (float)$this->cfg(self::CONFIG_PRICE_IN, '2');
        $pout = (float)$this->cfg(self::CONFIG_PRICE_OUT, '8');
        return round($tokensIn / 1000000 * $pin + $tokensOut / 1000000 * $pout, 4);
    }

    /** 限流缓存键（供测试清理复用） */
    public static function rateKeys(int $merId, string $task): array
    {
        $now = time();
        return [
            'min' => 'msd_ai_prod_rl_' . $task . '_m' . $merId . '_' . intdiv($now, 60),
            'day' => 'msd_ai_prod_rl_' . $task . '_d' . $merId . '_' . date('Ymd', $now),
            'ttl_day' => max(60, strtotime('tomorrow', $now) - $now),
        ];
    }

    /** 限流：按商户 + 任务；返回 '' 允许，否则 'rate_limited' */
    private function rateLimit(int $merId, string $task): string
    {
        $limits = self::LIMITS[$task] ?? ['min' => 10, 'day' => 100];
        $keys = self::rateKeys($merId, $task);
        try {
            if ((int)Cache::get($keys['min'], 0) >= $limits['min']) return 'rate_limited';
            if ((int)Cache::get($keys['day'], 0) >= $limits['day']) return 'rate_limited';
            Cache::set($keys['min'], (int)Cache::get($keys['min'], 0) + 1, 60);
            Cache::set($keys['day'], (int)Cache::get($keys['day'], 0) + 1, $keys['ttl_day']);
        } catch (\Throwable $e) {
            return '';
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

    // ================================================================ 审计日志（只写 AI 日志表；不存明文 PII/原始输入）

    private function writeLog(string $task, array $access, string $digest, array $data, array $opts): void
    {
        try {
            $result = [
                'degraded' => !empty($data['degraded']),
                'fallback_reason' => (string)($data['fallback_reason'] ?? ''),
                'source' => (string)($data['source'] ?? 'rule'),
                'warnings' => array_slice((array)($data['warnings'] ?? []), 0, 12),
            ];
            if ($task === 'copy') {
                $result['titles'] = $data['titles'] ?? [];
                $result['selling_points'] = $data['selling_points'] ?? [];
                $result['description'] = (string)($data['description'] ?? '');
            } elseif ($task === 'fields') {
                $result['fields'] = $data['fields'] ?? [];
                $result['field_count'] = count((array)($data['fields'] ?? []));
            } elseif ($task === 'optimize') {
                $result['field'] = (string)($data['field'] ?? '');
                $result['original_len'] = mb_strlen((string)($data['original'] ?? ''));
                $result['optimized'] = (string)($data['optimized'] ?? '');
                $result['optimized_len'] = mb_strlen((string)($data['optimized'] ?? ''));
                $result['points'] = array_slice((array)($data['points'] ?? []), 0, 8);
            } elseif ($task === 'category') {
                $result['candidates'] = $data['candidates'] ?? [];
            } elseif ($task === 'spec') {
                $result['template_ids'] = array_column((array)($data['templates'] ?? []), 'id');
            } elseif ($task === 'compliance') {
                $result['score'] = (int)($data['score'] ?? 0);
                $result['summary'] = (string)($data['summary'] ?? '');
                $result['counts'] = $data['counts'] ?? [];
                $result['all_pass'] = !empty($data['all_pass']);
                $result['model_polished'] = !empty($data['model_polished']);
                $ids = [];
                foreach ((array)($data['items'] ?? []) as $it) {
                    if (($it['level'] ?? '') !== 'green') $ids[] = (string)($it['id'] ?? '');
                }
                $result['issue_ids'] = array_slice($ids, 0, 30);
            }
            $result = AiAssistFactsBuilder::redactDeep($result);
            $tokensIn = (int)($opts['tokens_in'] ?? 0);
            $tokensOut = (int)($opts['tokens_out'] ?? 0);
            $promptVersion = '';
            if ($task === 'copy') $promptVersion = AiProductRules::PROMPT_COPY;
            elseif ($task === 'fields') $promptVersion = AiProductRules::PROMPT_COPY_FIELDS;
            elseif ($task === 'optimize') $promptVersion = AiProductRules::PROMPT_COPY_OPTIMIZE;
            elseif ($task === 'category') $promptVersion = AiProductRules::PROMPT_CATEGORY;
            elseif ($task === 'compliance') $promptVersion = AiProductRules::PROMPT_COMPLIANCE;
            $modelUsed = ($tokensIn + $tokensOut) > 0;
            $row = [
                'task' => $task,
                'uid' => (int)($access['uid'] ?? 0),
                'mer_id' => (int)($access['mer_id'] ?? 0),
                'provider' => $modelUsed ? $this->model->provider() : '',
                'model' => $modelUsed ? $this->model->model() : '',
                'prompt_version' => $promptVersion,
                'rule_version' => AiProductRules::RULE_VERSION,
                'source' => (string)($opts['source'] ?? ($data['source'] ?? 'rule')),
                'degraded' => !empty($data['degraded']) ? 1 : 0,
                'fallback_reason' => (string)($data['fallback_reason'] ?? ''),
                'is_cached' => (int)($opts['is_cached'] ?? 0),
                'latency_ms' => (int)($opts['latency_ms'] ?? 0),
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'cost_est' => $this->costEst($tokensIn, $tokensOut),
                'input_digest' => $digest,
                'input_meta' => $opts['input_meta'] ?? [],
                'result_json' => $result,
                'warnings_count' => (int)($opts['warnings_count'] ?? count((array)($data['warnings'] ?? []))),
                'create_time' => date('Y-m-d H:i:s'),
            ];
            $this->logRepo->create($row);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_prod] 日志写入失败：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
