<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 自动回复 · 网关薄封装（复用 AiGateway）
// +----------------------------------------------------------------------
// | 与 V6KefuAiGateway（话术推荐/摘要）同族，独立一个任务：
// |   task = v6.kefu.autoreply，scene = cs
// |   switch_key = msd_ai_kefu_autoreply_enabled（平台总闸，默认 1=开；Linf 拍板全开放）
// |   global_switch = true → 仍受 msd_ai_gateway_enabled / msd_ai_enabled 兜底
// |
// | 与 P0 的差异：
// |   · cache_ttl = 0：自动回复按「这一条买家消息」生成，不做结果缓存（避免旧口径复用）；
// |   · max_tokens 更小（自动回复只出 1 条 ≤120 字），成本更低；
// |   · degrade mode=none：AI 不可用 → 不发、转人工，绝不拿模板冒充 AI。
// |
// | 预算/配额：沿用网关日预算 msd_ai_daily_budget_cny、日调用上限 msd_ai_daily_cap；
// |   本任务另有 per_user_min/per_user_day/per_task_day 三道细配额，防单会话连发刷爆。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

use app\common\services\meishida\Ai\AiGateway;
use app\common\services\meishida\Ai\AiGatewayRuntime;

class V6KefuAutoReplyGateway
{
    const TASK = 'v6.kefu.autoreply';

    /** 平台总闸（已存在于生产配置；默认 1） */
    const SWITCH_KEY = 'msd_ai_kefu_autoreply_enabled';

    const PROMPT_VERSION = 'kefu-autoreply-v1';
    const RULE_VERSION = 'kefu-policy-1.0';
    const TEMPLATE_VERSION = 'kefu-ops-20261222';

    const TIMEOUT = 12;
    const MAX_TOKENS = 400;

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
                    'temperature' => (float)($cfg['temperature'] ?? 0.2),
                ]);
            },
        ]);
        return new AiGateway($deps, [self::TASK => self::taskDef()]);
    }

    /** 自动回复任务定义（1 条直接可发的话） */
    public static function taskDef(): array
    {
        return [
            'key' => self::TASK,
            'name' => 'V6 客服·AI 自动回复（8 类白名单，1 条直接发买家）',
            'scene' => 'cs',
            'phase' => 'V6-KEFU-AI-AUTOREPLY-P0',
            'status' => 'active',
            'delegate' => null,
            'switch_key' => self::SWITCH_KEY,
            'global_switch' => true,
            'roles' => [], // 系统任务：由人工消息触发，不走登录角色
            'quota' => [
                'enforced' => true,
                'per_user_min' => 10,
                'per_user_day' => 800,
                'per_task_day' => 800,
                'global_day' => 800,
            ],
            'timeout' => self::TIMEOUT,
            'cache_ttl' => 0, // 自动回复不缓存：一条消息一次生成，避免旧口径复用
            'max_tokens' => self::MAX_TOKENS,
            'temperature' => 0.2,
            'prompt_version' => self::PROMPT_VERSION,
            'rule_version' => self::RULE_VERSION,
            'template_version' => self::TEMPLATE_VERSION,
            'degrade' => ['mode' => 'none', 'note' => '自动回复 AI 不可用 → 不发，转人工'],
            'biz_type' => 'kefu_autoreply',
            'json' => true,
            'handler_class' => V6KefuAutoReplyHandler::class,
        ];
    }

    /**
     * 生成一条自动回复（失败不抛异常，统一信封）。
     * @param array $input intent/buyer_message/facts/merchant_name/recent
     * @param array $ctx   subject_type/subject_id/role/biz_type/biz_id/principal_key/principal_account
     */
    public function generate(array $input, array $ctx): array
    {
        return $this->gw->run(self::TASK, $input, $ctx);
    }

    /** 开关/预算快照（运维只读探针用） */
    public function state(): array
    {
        $st = $this->gw->switchState();
        return [
            'switch_key' => self::SWITCH_KEY,
            'task' => $st[self::TASK] ?? null,
            'budget' => $this->gw->budgetState(),
            'cache_ttl_s' => 0,
            'timeout_s' => self::TIMEOUT,
            'prompt_version' => self::PROMPT_VERSION,
        ];
    }

    /** 网关信封 → 降级码（与 P0 同一套前端口径） */
    public static function degradeCode(array $envelope): string
    {
        if (!empty($envelope['ok'])) return '';
        $status = (string)($envelope['meta']['status'] ?? '');
        $reason = (string)($envelope['meta']['degrade_reason'] ?? '');
        if ($status === 'disabled' || $reason === 'switch_off') return 'ai.disabled';
        if ($status === 'budget_exceeded' || $reason === 'budget_exceeded') return 'ai.budget_exceeded';
        if ($status === 'rate_limited' || $status === 'quota_exceeded') return 'ai.rate_limited';
        if ($status === 'bad_input') return 'ai.bad_input';
        if ($status === 'blocked') return 'ai.blocked';
        return 'ai.unavailable';
    }
}
