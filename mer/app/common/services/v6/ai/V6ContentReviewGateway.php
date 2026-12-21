<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · AI 内容巡检 · 网关薄封装
// +----------------------------------------------------------------------
// | 与 V6AiGateway（审核建议）同构：复用现有 AiGateway（开关/预算/配额/缓存/PII 闸门/审计），
// | 只做三件事：
// |   1) 注册任务 v6.product.content.review（开关 msd_ai_content_inspect_enabled，默认 0）
// |   2) 模型客户端统一走 qwen（V6QwenClient）
// |   3) 网关 status → V6 degraded 码（前端可读）
// |
// | 与审核建议的隔离（方案 01 文档 §三）：
// |   · 独立任务键 / 独立开关 / 独立配额 / 独立缓存前缀（网关按 task 区分）
// |   · 输出不含任何审核结论，不做通过/驳回倾向
// |   · 本任务允许 content_score（100% 规则算），但模型自评分只落 ai_score 供监控
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

use app\common\services\meishida\Ai\AiGateway;
use app\common\services\meishida\Ai\AiGatewayRuntime;

class V6ContentReviewGateway
{
    /** 任务键（写入 eb_meishida_ai_task_log.task） */
    const TASK = 'v6.product.content.review';

    /** 任务开关：默认关（灰度）；未配置/非 '1' = 关（fail-safe） */
    const SWITCH_KEY = 'msd_ai_content_inspect_enabled';

    const PROMPT_VERSION = 'v6-content-review-v1.1';
    const RULE_VERSION = 'v6-content-rule-1.0';
    const TEMPLATE_VERSION = 'tpl-20261220-v1';

    /**
     * 超时 35s（F4）：qwen-plus 本任务实测常在 13–20s 波动，20s 会贴线首跑超时；
     * 提到 35s 留足余量（生产容器 max_execution_time=0，Swoole 同步调用不会被打断）。
     * 缓存 24h（按商品内容版本缓存，内容没改不重复花钱）
     */
    const TIMEOUT = 35;
    const CACHE_TTL = 86400;
    const MAX_TOKENS = 1600;

    const DEGRADE_MAP = [
        'disabled' => 'ai.disabled',
        'budget_exceeded' => 'ai.budget_exceeded',
        'rate_limited' => 'ai.rate_limited',
        'quota_exceeded' => 'ai.quota_exceeded',
        'global_cap_exceeded' => 'ai.quota_exceeded',
        'error' => 'ai.unavailable',
        'model_timeout' => 'ai.timeout',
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
            'model_factory' => function (array $cfg) {
                return new V6QwenClient([
                    'timeout' => (int)($cfg['timeout'] ?? self::TIMEOUT),
                    'connect_timeout' => 3,
                    'max_tokens' => (int)($cfg['max_tokens'] ?? self::MAX_TOKENS),
                    'temperature' => (float)($cfg['temperature'] ?? 0.3),
                ]);
            },
        ]);
        return new AiGateway($deps, [self::TASK => self::taskDef()]);
    }

    /** 任务定义 */
    public static function taskDef(): array
    {
        return [
            'key' => self::TASK,
            'name' => 'V6 商户端·商品内容巡检与改写建议',
            'scene' => 'product',
            'phase' => 'V6-AI-CONTENT',
            'status' => 'active',
            'delegate' => null,
            // 默认关；global_switch=false → 不要求新总闸 msd_ai_gateway_enabled
            'switch_key' => self::SWITCH_KEY,
            'global_switch' => false,
            'roles' => [],
            'quota' => [
                'enforced' => true,
                'per_user_min' => 6,
                'per_user_day' => 50,
                'per_task_day' => 200,
                'global_day' => 200,
            ],
            'timeout' => self::TIMEOUT,
            'cache_ttl' => self::CACHE_TTL,
            'max_tokens' => self::MAX_TOKENS,
            'temperature' => 0.3,
            'prompt_version' => self::PROMPT_VERSION,
            'rule_version' => self::RULE_VERSION,
            'template_version' => self::TEMPLATE_VERSION,
            // 不降级伪造建议：模型不可用就返回 null + degraded，绝不拿模板冒充 after
            'degrade' => ['mode' => 'none', 'note' => '不降级伪造改写稿；模型不可用只保留规则问题'],
            'biz_type' => 'product',
            'json' => true,
            'handler_class' => V6ContentReviewHandler::class,
        ];
    }

    /**
     * 生成（或读缓存）一份内容巡检建议。
     *
     * @param array $input 已脱敏白名单入参（product_id/version/facts/segments/issues/limits）
     * @param array $ctx   subject_type/subject_id/role/principal_key/biz_type/biz_id
     * @return array{ok:bool,data:mixed,meta:array,degraded:bool,error:?array,gateway_version:string}
     */
    public function review(array $input, array $ctx): array
    {
        return $this->gw->run(self::TASK, $input, $ctx);
    }

    /** 开关是否开启（只读，不消耗配额） */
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
            'rule_version' => self::RULE_VERSION,
            'template_version' => self::TEMPLATE_VERSION,
        ];
    }

    /** 网关信封 → V6 degraded 码 */
    public static function degradeCode(array $envelope): string
    {
        if (!empty($envelope['ok'])) {
            return '';
        }
        $status = (string)($envelope['meta']['status'] ?? '');
        $reason = (string)($envelope['meta']['degrade_reason'] ?? '');
        // F4：超时单独成一个降级码（前端/看板可直接区分「超时」与「不可用」）
        if ($status === 'model_timeout' || $reason === 'model_timeout') {
            return 'ai.timeout';
        }
        if ($status === 'disabled' || $reason === 'switch_off') {
            return 'ai.disabled';
        }
        if ($status === 'budget_exceeded' || $reason === 'budget_exceeded') {
            return 'ai.budget_exceeded';
        }
        if ($status === 'bad_input' || $reason === 'bad_input') {
            return 'ai.bad_input';
        }
        return self::DEGRADE_MAP[$status] ?? 'ai.unavailable';
    }

    /** 该 degraded 码是否表示「本期不该再试」（开关/额度类，转 rules_only 而非 failed） */
    public static function isLimitCode(string $code): bool
    {
        return in_array($code, ['ai.disabled', 'ai.budget_exceeded', 'ai.quota_exceeded', 'ai.rate_limited'], true);
    }
}
