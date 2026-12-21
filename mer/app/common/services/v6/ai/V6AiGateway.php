<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · AI 网关薄封装（复用现有 AiGateway，不重写开关/预算/缓存/审计）
// +----------------------------------------------------------------------
// | 为什么是"薄封装"而不是另起一套：
// |   现有 app\common\services\meishida\Ai\AiGateway 已具备本任务需要的全部公共能力：
// |   任务开关 → 角色白名单 → PII 出站闸门 → 限流/配额/日预算 → 按脱敏入参哈希缓存 →
// |   模型调用 → JSON 解析/校验 → 出参脱敏 → 统一降级信封 → 审计落 eb_meishida_ai_task_log。
// |   本类只做三件事：
// |     1) 注册 V6 任务 `v6.product.audit.suggest`（开关绑 msd_ai_review_assist_enabled，
// |        不要求新总闸 msd_ai_gateway_enabled，避免老板库里没开总闸导致"未启用"）；
// |     2) 把 model_factory 换成 V6QwenClient（统一 qwen；不碰 AIOKK/DeepSeek 既有配置）；
// |     3) 把网关 status 翻译成 V6 前端可直接消费的 degraded 码：
// |        switch_off → ai.disabled / budget_exceeded → ai.budget_exceeded / 其余 → ai.unavailable。
// |
// | 缓存：cache_ttl = 3600s，缓存键 = md5(脱敏入参 + prompt/rule/template 版本)；
// |       入参含 product_id + version(更新时间+SKU 数+图数) → 即"按商品 + 版本缓存 1 小时"。
// | 预算：预算上限读 msd_ai_daily_budget_cny、调用上限读 msd_ai_daily_cap，均由网关内部完成。
// | 审计：由网关写 eb_meishida_ai_task_log（用户/场景/tokens/成本/耗时/结果），本类不重复写。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

use app\common\services\meishida\Ai\AiGateway;
use app\common\services\meishida\Ai\AiGatewayRuntime;

class V6AiGateway
{
    /** 任务键（写入审计 task 字段） */
    const TASK = 'v6.product.audit.suggest';

    /** 任务开关：沿用老板库里已开的 msd_ai_review_assist_enabled（≠ 新总闸） */
    const SWITCH_KEY = 'msd_ai_review_assist_enabled';

    const PROMPT_VERSION = 'v6-audit-suggest-v1';
    const RULE_VERSION = 'v6-rule-1.0';
    const TEMPLATE_VERSION = 'tpl-20261215-v2';

    /** 超时 12s（任务书）；缓存 1 小时 */
    const TIMEOUT = 12;
    const CACHE_TTL = 3600;
    const MAX_TOKENS = 1200;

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
            // 统一走 qwen：只换模型客户端，其余依赖（config/cache/audit/clock）沿用生产默认
            'model_factory' => function (array $cfg) {
                return new V6QwenClient([
                    'timeout' => (int)($cfg['timeout'] ?? self::TIMEOUT),
                    'connect_timeout' => 3,
                    'max_tokens' => (int)($cfg['max_tokens'] ?? self::MAX_TOKENS),
                    'temperature' => (float)($cfg['temperature'] ?? 0.1),
                ]);
            },
        ]);
        return new AiGateway($deps, [self::TASK => self::taskDef()]);
    }

    /** 任务定义（开关 / 超时 / 缓存 / 配额 / 版本号 / 处理器） */
    public static function taskDef(): array
    {
        return [
            'key' => self::TASK,
            'name' => 'V6 平台端·商品审核 AI 建议（结论倾向/缺项/风险/驳回话术）',
            'scene' => 'product',
            'phase' => 'V6-M1',
            'status' => 'active',
            'delegate' => null,
            // 沿用已开开关；global_switch=false → 不要求新总闸 msd_ai_gateway_enabled
            'switch_key' => self::SWITCH_KEY,
            'global_switch' => false,
            'roles' => [], // 权限由路由 _perm=product.audit.view 控制
            'quota' => [
                'enforced' => true,
                'per_user_min' => 6,
                'per_user_day' => 200,
                'per_task_day' => 500,
                'global_day' => 500,
            ],
            'timeout' => self::TIMEOUT,
            'cache_ttl' => self::CACHE_TTL,
            'max_tokens' => self::MAX_TOKENS,
            'temperature' => 0.1,
            'prompt_version' => self::PROMPT_VERSION,
            'rule_version' => self::RULE_VERSION,
            'template_version' => self::TEMPLATE_VERSION,
            // 不提供 degrade builder：模型不可用时返回 null + degraded，绝不拿模板冒充 AI 结论
            'degrade' => ['mode' => 'none', 'note' => '不降级伪造结论；缺项/风险/话术由规则与已审模板另行提供'],
            'biz_type' => 'product',
            'json' => true,
            'handler_class' => V6AuditSuggestHandler::class,
        ];
    }

    /**
     * 调用 AI 建议生成（失败不抛异常，统一信封）。
     *
     * @param array $input 已由 Service 脱敏的白名单入参：product_id / version / facts / rule / scripts
     * @param array $ctx   subject_type/subject_id/role/principal_key/principal_account/biz_type/biz_id
     * @return array{ok:bool,data:mixed,meta:array,degraded:bool,error:?array,gateway_version:string}
     */
    public function suggest(array $input, array $ctx): array
    {
        return $this->gw->run(self::TASK, $input, $ctx);
    }

    /** 开关是否开启（只读；不消耗配额） */
    public function switchOn(): bool
    {
        $st = $this->gw->switchState();
        return !empty($st[self::TASK]['enabled']);
    }

    /** 开关/预算快照（运维只读，不调模型） */
    public function state(): array
    {
        return [
            'task' => self::TASK,
            'switch_key' => self::SWITCH_KEY,
            'switch' => $this->gw->switchState()[self::TASK] ?? null,
            'budget' => $this->gw->budgetState(),
            'timeout_s' => self::TIMEOUT,
            'cache_ttl_s' => self::CACHE_TTL,
            'prompt_version' => self::PROMPT_VERSION,
            'template_version' => self::TEMPLATE_VERSION,
        ];
    }

    /** 网关信封 → V6 degraded 码（前端据此显示"AI 未启用/超预算/暂不可用"） */
    public static function degradeCode(array $envelope): string
    {
        if (!empty($envelope['ok'])) return '';
        $status = (string)($envelope['meta']['status'] ?? '');
        $reason = (string)($envelope['meta']['degrade_reason'] ?? '');
        if ($status === 'disabled' || $reason === 'switch_off') return 'ai.disabled';
        if ($status === 'budget_exceeded' || $reason === 'budget_exceeded') return 'ai.budget_exceeded';
        if ($status === 'bad_input' || $reason === 'bad_input') return 'ai.bad_input';
        return self::DEGRADE_MAP[$status] ?? 'ai.unavailable';
    }
}
