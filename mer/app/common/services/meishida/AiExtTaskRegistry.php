<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 任务注册表（独立文件，不修改 base 的 AiTaskRegistry）
// |
// | 设计：通过 `new AiGateway(null, AiExtTaskRegistry::tasks())` 把本批 5 个任务注册进
// |       既有 AiGateway（预算/限流/脱敏/审计/缓存/降级），无需改 base 任何文件。
// |
// | 任务与开关（config_key ≤32 字符；默认 0）：
// |   admin.review  审核扩展（售后/提现/买家认证/推广员）  msd_ai_admin_review_enabled（既有键，已确认生产存在=0，复用）
// |   admin.profit  分润规则/规则集 校验+试算+解释         msd_ai_admin_profit_enabled
// |   admin.import  商品批量导入失败行纠错                 msd_ai_admin_import_enabled
// |   admin.diag    支付/对账/分润异常只读诊断             msd_ai_admin_diag_enabled
// |   admin.help    页面帮助/全局运营助手问答              msd_ai_admin_help_enabled
// |
// | 权限节点（SQL：12373-12377，挂 base AI 组 12367 下；is_show=0,is_menu=0；role21 授，role22 无；超管绕过）：
// |   12373 meishida/ai-admin/ext/review
// |   12374 meishida/ai-admin/ext/profit
// |   12375 meishida/ai-admin/ext/import
// |   12376 meishida/ai-admin/ext/diag
// |   12377 meishida/ai-admin/ext/help（同时守卫 feedback 端点）
// |
// | 角色白名单：msd_ai_admin_roles（与 base 共用；缺省 21；'0'=仅超管；超管绕过）。本批 SQL 不写该键。
// | 总闸：msd_ai_gateway_enabled（沿用既有；本批不改）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiExtTaskRegistry
{
    const GATEWAY_SWITCH = 'msd_ai_gateway_enabled';
    const ROLES_KEY = 'msd_ai_admin_roles';
    const DEFAULT_ROLE_IDS = [21];

    /** 任务键（审计 task 字段；与 base 的 admin.config/owner/form/notify 不冲突） */
    const TASKS = ['admin.review', 'admin.profit', 'admin.import', 'admin.diag', 'admin.help'];

    /** 任务 → 短键（status 的 tasks 键） */
    const TASK_SHORT = [
        'admin.review' => 'review',
        'admin.profit' => 'profit',
        'admin.import' => 'import',
        'admin.diag' => 'diag',
        'admin.help' => 'help',
    ];

    /** 短键 → 任务 */
    const SHORT_TASK = [
        'review' => 'admin.review',
        'profit' => 'admin.profit',
        'import' => 'admin.import',
        'diag' => 'admin.diag',
        'help' => 'admin.help',
        'admin.review' => 'admin.review',
        'admin.profit' => 'admin.profit',
        'admin.import' => 'admin.import',
        'admin.diag' => 'admin.diag',
        'admin.help' => 'admin.help',
    ];

    /** 任务 → 开关 key（全部 ≤32 字符） */
    const TASK_SWITCH = [
        'admin.review' => 'msd_ai_admin_review_enabled',
        'admin.profit' => 'msd_ai_admin_profit_enabled',
        'admin.import' => 'msd_ai_admin_import_enabled',
        'admin.diag' => 'msd_ai_admin_diag_enabled',
        'admin.help' => 'msd_ai_admin_help_enabled',
    ];

    /** 任务 → 权限节点 route 字符串（= SQL eb_system_menu.route） */
    const TASK_NODE = [
        'admin.review' => 'meishida/ai-admin/ext/review',
        'admin.profit' => 'meishida/ai-admin/ext/profit',
        'admin.import' => 'meishida/ai-admin/ext/import',
        'admin.diag' => 'meishida/ai-admin/ext/diag',
        'admin.help' => 'meishida/ai-admin/ext/help',
    ];

    /** 任务 → 菜单节点 ID（仅文档/status 展示；鉴权由 AdminAuthMiddleware 按 route 字符串校验） */
    const TASK_MENU_ID = [
        'admin.review' => 12373,
        'admin.profit' => 12374,
        'admin.import' => 12375,
        'admin.diag' => 12376,
        'admin.help' => 12377,
    ];

    /** 审核 domain → 任务 */
    const REVIEW_DOMAINS = ['after_sale', 'withdraw', 'buyer_auth', 'promoter'];

    /** 诊断 domain */
    const DIAG_DOMAINS = ['pay', 'recon', 'profit'];

    /** 分润 domain */
    const PROFIT_DOMAINS = ['rule', 'rule_set'];

    const TASK_DEFAULT_PAGE = [
        'admin.review' => 'after-sale',
        'admin.profit' => 'profit-rule',
        'admin.import' => 'product-import',
        'admin.diag' => 'pay-monitor',
        'admin.help' => 'help',
    ];

    /** 各任务承载页面（用于 status 入口显隐） */
    const TASK_PAGES = [
        'admin.review' => ['after-sale', 'settlement', 'withdraw', 'buyer-auth', 'promoter-apply', 'promoter', 'promoter-review'],
        'admin.profit' => ['profit-rule', 'profit-rule-set', 'profit-rule-set-edit', 'profit-role-type', 'profit-rule-change', 'profit-snapshot'],
        'admin.import' => ['product-import'],
        'admin.diag' => ['pay-monitor', 'pay-recon', 'profit-recon', 'profit-abnormal', 'profit-health'],
        'admin.help' => ['help'],
    ];

    /**
     * 页面别名归一（兼容路由路径、驼峰、下划线等）。
     * 注意：未列出的安全 page slug 不报错——统一按 admin.help（全局助手）处理；
     *       status 端对未知 page 只返回通用 help 可用性。
     */
    const PAGE_ALIASES = [
        'after-sale' => 'after-sale', 'after_sale' => 'after-sale', 'aftersale' => 'after-sale',
        'meishida/after-sale' => 'after-sale', 'meishida_after_sale' => 'after-sale',
        'settlement' => 'settlement', 'withdraw' => 'settlement', 'withdraw-review' => 'settlement',
        'withdraw_review' => 'settlement', 'settlement-withdraw' => 'settlement',
        'meishida/settlement' => 'settlement',
        'buyer-auth' => 'buyer-auth', 'buyer_auth' => 'buyer-auth', 'buyerauth' => 'buyer-auth',
        'meishida/buyer-auth' => 'buyer-auth',
        'promoter-apply' => 'promoter-apply', 'promoter_apply' => 'promoter-apply', 'promoterapply' => 'promoter-apply',
        'promoter-review' => 'promoter-apply', 'promoter_review' => 'promoter-apply', 'promoterreview' => 'promoter-apply',
        'promoter' => 'promoter', 'meishida/promoter' => 'promoter', 'meishida/promoter-apply' => 'promoter-apply',
        'profit-rule' => 'profit-rule', 'profit_rule' => 'profit-rule', 'meishida/profit-rule' => 'profit-rule',
        'profit-rule-set' => 'profit-rule-set', 'profit_rule_set' => 'profit-rule-set',
        'meishida/profit-rule-set' => 'profit-rule-set',
        'profit-rule-set-edit' => 'profit-rule-set-edit', 'profit_rule_set_edit' => 'profit-rule-set-edit',
        'profit-rule-set/edit' => 'profit-rule-set-edit', 'meishida/profit-rule-set/edit' => 'profit-rule-set-edit',
        'profit-role-type' => 'profit-role-type', 'profit_role_type' => 'profit-role-type',
        'profit-rule-change' => 'profit-rule-change', 'profit_rule_change' => 'profit-rule-change',
        'profit-snapshot' => 'profit-snapshot', 'profit_snapshot' => 'profit-snapshot',
        'product-import' => 'product-import', 'product_import' => 'product-import', 'productimport' => 'product-import',
        'meishida/product-import' => 'product-import',
        'pay-monitor' => 'pay-monitor', 'pay_monitor' => 'pay-monitor', 'paymonitor' => 'pay-monitor',
        'meishida/pay-monitor' => 'pay-monitor',
        'pay-recon' => 'pay-recon', 'pay_recon' => 'pay-recon', 'payrecon' => 'pay-recon',
        'meishida/pay-recon' => 'pay-recon',
        'profit-recon' => 'profit-recon', 'profit_recon' => 'profit-recon', 'profit-abnormal' => 'profit-recon',
        'profit_abnormal' => 'profit-recon', 'profit-alert' => 'profit-recon', 'profit-health' => 'profit-recon',
        'commission' => 'commission', 'commission-config' => 'commission', 'meishida/commission' => 'commission',
        'merchant-owner' => 'merchant-owner', 'merchant_owner' => 'merchant-owner',
        'role-binding' => 'role-binding', 'role_binding' => 'role-binding', 'report' => 'role-binding',
        'beta-apply' => 'beta-apply', 'beta_apply' => 'beta-apply', 'meishida/beta-apply' => 'beta-apply',
        'product-manage' => 'product-manage', 'product_manage' => 'product-manage',
        'product-form' => 'product-manage', 'product-form-create' => 'product-manage',
        'product-form-edit' => 'product-manage',
        'notice' => 'notice', 'announcement' => 'notice', 'notification' => 'notification',
        'notice-config' => 'notification', 'cate' => 'cate', 'oplog' => 'oplog',
        'help' => 'help', 'global' => 'help',
    ];

    /** 页面 → 任务（未列出的页面走 help） */
    const PAGE_TASK = [
        'after-sale' => 'admin.review',
        'settlement' => 'admin.review',
        'buyer-auth' => 'admin.review',
        'promoter-apply' => 'admin.review',
        'promoter' => 'admin.review',
        'profit-rule' => 'admin.profit',
        'profit-rule-set' => 'admin.profit',
        'profit-rule-set-edit' => 'admin.profit',
        'profit-role-type' => 'admin.profit',
        'profit-rule-change' => 'admin.profit',
        'profit-snapshot' => 'admin.profit',
        'product-import' => 'admin.import',
        'pay-monitor' => 'admin.diag',
        'pay-recon' => 'admin.diag',
        'profit-recon' => 'admin.diag',
        'help' => 'admin.help',
    ];

    /** 页面 → 审核 domain（review 页） */
    const PAGE_REVIEW_DOMAIN = [
        'after-sale' => 'after_sale',
        'settlement' => 'withdraw',
        'buyer-auth' => 'buyer_auth',
        'promoter-apply' => 'promoter',
        'promoter' => 'promoter',
    ];

    /** 页面 → 诊断 domain（diag 页） */
    const PAGE_DIAG_DOMAIN = [
        'pay-monitor' => 'pay',
        'pay-recon' => 'recon',
        'profit-recon' => 'profit',
    ];

    /** 页面 → 分润 domain（profit 页） */
    const PAGE_PROFIT_DOMAIN = [
        'profit-rule' => 'rule',
        'profit-rule-set' => 'rule_set',
        'profit-rule-set-edit' => 'rule_set',
        'profit-role-type' => 'rule_set',
        'profit-rule-change' => 'rule_set',
        'profit-snapshot' => 'rule_set',
    ];

    /** 安全 page slug（未收录页面走通用帮助） */
    public static function isSafePage(string $page): bool
    {
        return $page !== '' && strlen($page) <= 48 && preg_match('/^[a-z0-9][a-z0-9\-_\/]*$/', $page) === 1;
    }

    /**
     * 5 个任务定义（交给 AiGateway::registerTask；字段与 AiTaskRegistry::normalize 兼容）。
     */
    public static function tasks(): array
    {
        $handler = '\\app\\common\\services\\meishida\\Ai\\AdminExtAssistHandler';
        $ruleV = 'admin-ext-rule-20261215';
        $tplV = 'admin-ext-tpl-20261215';
        $degrade = ['mode' => 'rules+template', 'note' => '确定性规则/模板（不调模型）：规则事实、风险、话术/示例与静态帮助'];
        $q = ['enforced' => true, 'per_user_min' => 6, 'per_user_day' => 100, 'per_task_day' => 100, 'global_day' => 300];

        return [
            'admin.review' => [
                'key' => 'admin.review',
                'name' => '后台 AI 扩展·审核助手（售后/提现/买家认证/推广员）',
                'scene' => 'admin', 'phase' => '1.0.272', 'status' => 'active', 'delegate' => null,
                'switch_key' => self::TASK_SWITCH['admin.review'], 'global_switch' => true, 'roles' => [],
                'quota' => $q, 'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 2400, 'temperature' => 0.15,
                'prompt_version' => 'admin-ext-review-v1', 'rule_version' => $ruleV, 'template_version' => $tplV,
                'degrade' => $degrade + ['note' => '规则检查清单 + 依据/风险/话术/驳回模板（不调模型）'],
                'biz_type' => 'admin_ext_review', 'json' => true, 'handler_class' => $handler,
            ],
            'admin.profit' => [
                'key' => 'admin.profit',
                'name' => '后台 AI 扩展·分润规则/规则集 校验+试算+解释',
                'scene' => 'admin', 'phase' => '1.0.272', 'status' => 'active', 'delegate' => null,
                'switch_key' => self::TASK_SWITCH['admin.profit'], 'global_switch' => true, 'roles' => [],
                'quota' => $q, 'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 2800, 'temperature' => 0.15,
                'prompt_version' => 'admin-ext-profit-v1', 'rule_version' => $ruleV, 'template_version' => $tplV,
                'degrade' => $degrade + ['note' => '确定性校验结果 + 引擎试算结果（AI 仅解释；不调模型）'],
                'biz_type' => 'admin_ext_profit', 'json' => true, 'handler_class' => $handler,
            ],
            'admin.import' => [
                'key' => 'admin.import',
                'name' => '后台 AI 扩展·商品批量导入失败行纠错',
                'scene' => 'admin', 'phase' => '1.0.272', 'status' => 'active', 'delegate' => null,
                'switch_key' => self::TASK_SWITCH['admin.import'], 'global_switch' => true, 'roles' => [],
                'quota' => ['enforced' => true, 'per_user_min' => 6, 'per_user_day' => 60, 'per_task_day' => 60, 'global_day' => 200],
                'timeout' => 25, 'cache_ttl' => 300, 'max_tokens' => 2600, 'temperature' => 0.15,
                'prompt_version' => 'admin-ext-import-v1', 'rule_version' => $ruleV, 'template_version' => $tplV,
                'degrade' => $degrade + ['note' => '逐行确定性原因 + 修正建议 + 可下载修正示例 CSV（不调模型）'],
                'biz_type' => 'admin_ext_import', 'json' => true, 'handler_class' => $handler,
            ],
            'admin.diag' => [
                'key' => 'admin.diag',
                'name' => '后台 AI 扩展·支付/对账/分润异常只读诊断',
                'scene' => 'admin', 'phase' => '1.0.272', 'status' => 'active', 'delegate' => null,
                'switch_key' => self::TASK_SWITCH['admin.diag'], 'global_switch' => true, 'roles' => [],
                'quota' => ['enforced' => true, 'per_user_min' => 6, 'per_user_day' => 80, 'per_task_day' => 80, 'global_day' => 200],
                'timeout' => 20, 'cache_ttl' => 180, 'max_tokens' => 2400, 'temperature' => 0.15,
                'prompt_version' => 'admin-ext-diag-v1', 'rule_version' => $ruleV, 'template_version' => $tplV,
                'degrade' => $degrade + ['note' => '只读聚合摘要 + 错误码字典 + 排查步骤模板（不调模型）'],
                'biz_type' => 'admin_ext_diag', 'json' => true, 'handler_class' => $handler,
            ],
            'admin.help' => [
                'key' => 'admin.help',
                'name' => '后台 AI 扩展·页面帮助/全局运营助手问答',
                'scene' => 'admin', 'phase' => '1.0.272', 'status' => 'active', 'delegate' => null,
                'switch_key' => self::TASK_SWITCH['admin.help'], 'global_switch' => true, 'roles' => [],
                'quota' => ['enforced' => true, 'per_user_min' => 10, 'per_user_day' => 120, 'per_task_day' => 200, 'global_day' => 300],
                'timeout' => 15, 'cache_ttl' => 600, 'max_tokens' => 1400, 'temperature' => 0.2,
                'prompt_version' => 'admin-ext-help-v1', 'rule_version' => $ruleV, 'template_version' => $tplV,
                'degrade' => $degrade + ['note' => '内置页面帮助目录（步骤/去哪找/字段解释/教程深链；不调模型）'],
                'biz_type' => 'admin_ext_help', 'json' => true, 'handler_class' => $handler,
            ],
        ];
    }

    /** 全部扩展任务开关 key（用于 SQL/verify 对照） */
    public static function taskSwitchKeys(): array
    {
        return array_values(self::TASK_SWITCH);
    }

    /** page 归一；非法（超长/非法字符）返回 '' */
    public static function normalizePage(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') return '';
        // 去掉 query / hash 前缀；允许 /admin/meishida/xxx 形式
        $raw = preg_replace('/[?#].*$/', '', $raw);
        $raw = preg_replace('#^/?(?:sys/)?(?:admin/)?#', '', (string)$raw);
        $raw = trim((string)$raw, '/');
        if (isset(self::PAGE_ALIASES[$raw])) return self::PAGE_ALIASES[$raw];
        if (self::isSafePage($raw)) return (string)$raw;
        return '';
    }

    /** task 归一（接受短键/全键）；非法返回 '' */
    public static function normalizeTask(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') return '';
        return self::SHORT_TASK[$raw] ?? '';
    }
}
