<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 助手 · 网关薄封装（复用 AiGateway，不重写开关/预算/缓存/审计）
// +----------------------------------------------------------------------
// | 复用既有能力（app\common\services\meishida\Ai\AiGateway）：
// |   任务开关 → 角色白名单 → PII 出站闸门 → 限流/配额/日预算 → 按入参哈希缓存 →
// |   模型调用 → JSON 解析/校验 → 出参脱敏 → 统一降级信封 → 审计落 eb_meishida_ai_task_log。
// |
// | 本类只做四件事：
// |   1) 注册两个 V6 客服任务：v6.kefu.suggest（3 条话术）/ v6.kefu.summary（买家诉求摘要）；
// |   2) 开关统一绑既有配置键 `msd_ai_cs_reply_enabled`（库里已有，默认 0=关，与平台其它 AI 开关同族）；
// |   3) 模型统一走 V6QwenClient（qwen-plus，复用生产 .env 的 DASHSCOPE_API_KEY / AI_TEXT_MODEL）；
// |   4) 把网关 status 翻译成前端看得懂的降级码：ai.disabled / ai.budget_exceeded / ai.unavailable。
// |
// | 缓存：cache_ttl = 300s（老板要求「同一会话 5 分钟内不重复生成」）。
// |   缓存键 = md5(入参 + prompt/rule/template 版本)；入参里带 last_log_id + 消息内容摘要，
// |   所以「同一会话且没有新消息」→ 命中缓存（0 token）；买家发了新消息 → 自动换键重新生成，
// |   不会把 5 分钟前的过期话术当现行话术。
// |
// | 预算/配额：沿用网关的 msd_ai_daily_budget_cny=100 元/日、msd_ai_daily_cap 调用数上限；
// |   本任务另有 per_user_min/per_user_day/per_task_day 三道细配额，防止运营连点刷爆。
// |
// | 降级：degrade.mode = none —— AI 不可用就返回空（前端不显示），绝不拿模板冒充 AI 生成。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

use app\common\services\meishida\Ai\AiGateway;
use app\common\services\meishida\Ai\AiGatewayRuntime;

class V6KefuAiGateway
{
    /** 任务键（写入审计 task 字段） */
    const TASK_SUGGEST = 'v6.kefu.suggest';
    const TASK_SUMMARY = 'v6.kefu.summary';

    /** 任务开关：沿用库里已有的客服 AI 配置键（默认 0=关；平台后台/运维置 1 即开） */
    const SWITCH_KEY = 'msd_ai_cs_reply_enabled';

    const PROMPT_VERSION_SUGGEST = 'kefu-suggest-v1';
    const PROMPT_VERSION_SUMMARY = 'kefu-summary-v1';
    const RULE_VERSION = 'kefu-policy-1.0';
    const TEMPLATE_VERSION = 'kefu-ops-20261222';

    /** 5 分钟缓存（老板口径：同一会话 5 分钟内不重复生成） */
    const CACHE_TTL = 300;
    const TIMEOUT = 12;
    const MAX_TOKENS_SUGGEST = 900;
    const MAX_TOKENS_SUMMARY = 500;

    /** 网关 status → V6 degraded 码 */
    const DEGRADE_MAP = [
        'disabled' => 'ai.disabled',
        'budget_exceeded' => 'ai.budget_exceeded',
        'rate_limited' => 'ai.rate_limited',
        'quota_exceeded' => 'ai.quota_exceeded',
        'error' => 'ai.unavailable',
        'bad_input' => 'ai.bad_input',
        'blocked' => 'ai.blocked',
    ];

    /** @var AiGateway */
    private $gw;

    public function __construct(?AiGateway $gw = null)
    {
        $this->gw = $gw !== null ? $gw : self::build();
    }

    public static function build(): AiGateway
    {
        $deps = AiGatewayRuntime::defaultDeps([
            // 统一走 qwen：只换模型客户端，其它依赖（config/cache/audit/clock）沿用生产默认
            'model_factory' => function (array $cfg) {
                return new V6QwenClient([
                    'timeout' => (int)($cfg['timeout'] ?? self::TIMEOUT),
                    'connect_timeout' => 3,
                    'max_tokens' => (int)($cfg['max_tokens'] ?? self::MAX_TOKENS_SUGGEST),
                    'temperature' => (float)($cfg['temperature'] ?? 0.4),
                ]);
            },
        ]);
        return new AiGateway($deps, [
            self::TASK_SUGGEST => self::suggestTaskDef(),
            self::TASK_SUMMARY => self::summaryTaskDef(),
        ]);
    }

    /** 话术推荐任务定义（3 条草稿 + 红线标记） */
    public static function suggestTaskDef(): array
    {
        return [
            'key' => self::TASK_SUGGEST,
            'name' => 'V6 平台端·客服 AI 话术推荐（3 条草稿 + 需人工确认标记）',
            'scene' => 'cs',
            'phase' => 'V6-KEFU-AI-P0',
            'status' => 'active',
            'delegate' => null,
            'switch_key' => self::SWITCH_KEY,
            'global_switch' => true,
            'roles' => [], // 权限由路由 _perm=kefu.view 控制
            'quota' => [
                'enforced' => true,
                'per_user_min' => 20,
                'per_user_day' => 600,
                'per_task_day' => 1500,
                'global_day' => 1500,
            ],
            'timeout' => self::TIMEOUT,
            'cache_ttl' => self::CACHE_TTL,
            'max_tokens' => self::MAX_TOKENS_SUGGEST,
            'temperature' => 0.4,
            'prompt_version' => self::PROMPT_VERSION_SUGGEST,
            'rule_version' => self::RULE_VERSION,
            'template_version' => self::TEMPLATE_VERSION,
            // 不降级伪造话术：AI 不可用 → 返回空，前端整块不显示
            'degrade' => ['mode' => 'none', 'note' => 'AI 不可用时不展示推荐（不用模板冒充 AI）'],
            'biz_type' => 'kefu_session',
            'json' => true,
            'handler_class' => V6KefuSuggestHandler::class,
        ];
    }

    /** 智能摘要任务定义（买家想要什么） */
    public static function summaryTaskDef(): array
    {
        return [
            'key' => self::TASK_SUMMARY,
            'name' => 'V6 平台端·客服 AI 会话摘要（买家想要什么/急不急）',
            'scene' => 'cs',
            'phase' => 'V6-KEFU-AI-P0',
            'status' => 'active',
            'delegate' => null,
            'switch_key' => self::SWITCH_KEY,
            'global_switch' => true,
            'roles' => [],
            'quota' => [
                'enforced' => true,
                'per_user_min' => 20,
                'per_user_day' => 600,
                'per_task_day' => 1500,
                'global_day' => 1500,
            ],
            'timeout' => self::TIMEOUT,
            'cache_ttl' => self::CACHE_TTL,
            'max_tokens' => self::MAX_TOKENS_SUMMARY,
            'temperature' => 0.2,
            'prompt_version' => self::PROMPT_VERSION_SUMMARY,
            'rule_version' => self::RULE_VERSION,
            'template_version' => self::TEMPLATE_VERSION,
            'degrade' => ['mode' => 'none', 'note' => 'AI 不可用时不显示摘要'],
            'biz_type' => 'kefu_session',
            'json' => true,
            'handler_class' => V6KefuSummaryHandler::class,
        ];
    }

    /**
     * 话术推荐（失败不抛异常，统一信封）。
     * @param array $input 已脱敏入参：session_id/messages/kb/history_replies/product/policy/last_log_id/context_digest
     * @param array $ctx   subject_type/subject_id/role/biz_type/biz_id/principal_key/force_refresh
     */
    public function suggest(array $input, array $ctx): array
    {
        return $this->gw->run(self::TASK_SUGGEST, $input, $ctx);
    }

    /** 智能摘要 */
    public function summary(array $input, array $ctx): array
    {
        return $this->gw->run(self::TASK_SUMMARY, $input, $ctx);
    }

    /** 开关是否开启（只读，不消耗配额） */
    public function switchOn(): bool
    {
        $st = $this->gw->switchState();
        return !empty($st[self::TASK_SUGGEST]['enabled']);
    }

    /** 开关/预算快照（运维只读探针用） */
    public function state(): array
    {
        $st = $this->gw->switchState();
        return [
            'switch_key' => self::SWITCH_KEY,
            'suggest' => $st[self::TASK_SUGGEST] ?? null,
            'summary' => $st[self::TASK_SUMMARY] ?? null,
            'budget' => $this->gw->budgetState(),
            'cache_ttl_s' => self::CACHE_TTL,
            'timeout_s' => self::TIMEOUT,
            'prompt_version' => self::PROMPT_VERSION_SUGGEST,
            'template_version' => self::TEMPLATE_VERSION,
        ];
    }

    /** 网关信封 → V6 degraded 码（前端据此决定「不显示」而不是报错） */
    public static function degradeCode(array $envelope): string
    {
        if (!empty($envelope['ok'])) return '';
        $status = (string)($envelope['meta']['status'] ?? '');
        $reason = (string)($envelope['meta']['degrade_reason'] ?? '');
        if ($status === 'disabled' || $reason === 'switch_off') return 'ai.disabled';
        if ($status === 'budget_exceeded' || $reason === 'budget_exceeded') return 'ai.budget_exceeded';
        if ($status === 'rate_limited' || $status === 'quota_exceeded') return 'ai.rate_limited';
        if ($status === 'bad_input') return 'ai.bad_input';
        return self::DEGRADE_MAP[$status] ?? 'ai.unavailable';
    }
}
