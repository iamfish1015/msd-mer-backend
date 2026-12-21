<?php
// +----------------------------------------------------------------------
// | 每食达 · AiGateway（W6）· 任务注册表
// | 统一任务键、开关映射、配额、超时、缓存 TTL、降级策略与模型参数。
// |
// | 开关约定（2026-12-15 lead 批准）：
// |   - 新任务总闸：`msd_ai_gateway_enabled`（默认 0；**不使用**既有 `msd_ai_enabled`，
// |     后者联动 PackExtractService 包装图识别，互不影响）；
// |   - 分任务开关：`msd_ai_<slug>_enabled`（默认 0；≤32 字符，受 eb_system_config_value.config_key varchar(32) 限制）；
// |   - P0 join.review：走既有 `msd_ai_review_assist_enabled`，global_switch=false（保持 P0 现行为）。
// |
// | 说明：`msd_ai_product_cate_enabled` / `msd_ai_product_comp_enabled` 为适配 config_key 32 字符上限的短键；
// |      W2/W3/W4 实际开关名可能不同（如 W3 可能采用 suite 级 `msd_ai_product_publish_enabled`），
// |      以各 builder 实际为准，1.0.268 迁移时用 registerTask()/配置映射收敛（见 ADAPTER.md）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class AiTaskRegistry
{
    const GLOBAL_SWITCH = 'msd_ai_gateway_enabled'; // 新任务总闸（默认 0；不动 msd_ai_enabled）
    const BUDGET_KEY = 'msd_ai_daily_budget_cny';
    const PRICE_IN_KEY = 'msd_ai_price_in_per_m';
    const PRICE_OUT_KEY = 'msd_ai_price_out_per_m';
    const DAILY_CAP_KEY = 'msd_ai_daily_cap';

    const DEFAULT_DAILY_BUDGET_CNY = 100.0;
    const DEFAULT_PRICE_IN_PER_M = 2.0;
    const DEFAULT_PRICE_OUT_PER_M = 8.0;
    const DEFAULT_DAILY_CAP = 300;

    /** 默认配额（单用户/任务/全局），可在 task 定义里覆盖 */
    const DEFAULT_QUOTA = [
        'enforced' => true,
        'per_user_min' => 10,
        'per_user_day' => 100,
        'per_task_day' => 300,
        'global_day' => 300,
    ];

    /** P0 既有开关（仅 join.review 使用；网关不写、不改） */
    const P0_REVIEW_SWITCH = 'msd_ai_review_assist_enabled';

    /**
     * 内置任务定义（join.review 为 active；W2/W3/W4 与后续为 planned，
     * 由各 builder 在 1.0.268 通过 registerTask() 注入 prompt_builder/validator/degrade 后启用）。
     */
    public static function builtin(): array
    {
        $tasks = [];

        // ---------------- P0 入驻审核助手（委托适配 P0 AiAssistService；行为保持不变）
        $tasks['join.review'] = [
            'key' => 'join.review',
            'name' => '入驻审核 AI 助手（P0，包装现有 AiAssistService）',
            'scene' => 'join',
            'phase' => 'P0',
            'status' => 'active',
            'delegate' => 'p0_assist',
            'switch_key' => self::P0_REVIEW_SWITCH,
            'global_switch' => false,
            'roles' => [],
            'quota' => ['enforced' => false, 'per_user_min' => 0, 'per_user_day' => 0, 'per_task_day' => 0, 'global_day' => 0,
                'note' => '沿用 P0 内部限流：管理员 10/分、100/日；单申请 5/10 分；全局 300/日；缓存 600s'],
            'timeout' => 20,
            'cache_ttl' => 600,
            'max_tokens' => 2800,
            'temperature' => 0.1,
            'prompt_version' => 'assist-join-v2',
            'rule_version' => '1.1',
            'template_version' => 'tpl-20261215-v2',
            'degrade' => ['mode' => 'p0_builtin', 'note' => 'P0 内置规则清单 + 模板话术（T01–T09）；网关不重复降级'],
            'biz_type' => 'join_apply',
            'json' => true,
        ];

        // ---------------- W2 入驻 AI 陪跑 / 补件助手（1.0.267；预计 2026-12-15 接入）
        $tasks['join.guide'] = self::planned('join.guide', '入驻 AI 陪跑（帮我填/缺项/类目推荐/拍摄规范）', 'join', '1.0.267', [
            'switch_key' => 'msd_ai_join_guide_enabled',
            'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 2000, 'temperature' => 0.2,
            'prompt_version' => 'join-guide-v1',
            'degrade_note' => '类目映射/缺项清单/拍摄规范模板',
            'biz_type' => 'join_draft',
            'w2_expected_switch' => 'msd_ai_join_guide_enabled',
        ]);
        $tasks['join.fix'] = self::planned('join.fix', '入驻补件助手（退回原因→整改清单/话术）', 'join', '1.0.267', [
            'switch_key' => 'msd_ai_join_fix_enabled',
            'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 2000, 'temperature' => 0.1,
            'prompt_version' => 'join-fix-v1',
            'degrade_note' => '退回原因→缺项映射 + 补件模板话术',
            'biz_type' => 'join_apply',
            'w2_expected_switch' => 'msd_ai_join_fix_enabled',
        ]);

        // ---------------- W4 商品管理·驳回修正助手
        $tasks['product.fix'] = self::planned('product.fix', '商品驳回修正助手（驳回原因→建议+定位）', 'product', '1.0.267', [
            'switch_key' => 'msd_ai_product_fix_enabled',
            'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 1800, 'temperature' => 0.1,
            'prompt_version' => 'product-fix-v1',
            'degrade_note' => '驳回原因→字段映射/整改模板（规则为主）',
            'biz_type' => 'product',
            'w4_expected_switch' => 'msd_ai_product_fix_enabled',
        ]);

        // ---------------- W3 发布商品 AI 升级（1.0.267 独立实现；1.0.268 迁入网关）
        $tasks['product.copy'] = self::planned('product.copy', '商品文案/灵感（标题/卖点/简介 3 版）', 'product', '1.0.267', [
            'switch_key' => 'msd_ai_product_copy_enabled',
            'quota' => array_merge(self::DEFAULT_QUOTA, ['per_user_min' => 6, 'per_user_day' => 60]),
            'timeout' => 20, 'cache_ttl' => 600, 'max_tokens' => 2200, 'temperature' => 0.5,
            'prompt_version' => 'product-copy-v1',
            'degrade_note' => '已填信息静态模板（标题/卖点/简介骨架）',
            'biz_type' => 'product',
            'w3_expected_switch' => 'msd_ai_product_publish_enabled（或套件/分任务键，以 W3 实际为准）',
        ]);
        $tasks['product.category'] = self::planned('product.category', '类目推荐（商品名/属性→类目候选）', 'product', '1.0.267', [
            'switch_key' => 'msd_ai_product_cate_enabled',
            'timeout' => 15, 'cache_ttl' => 600, 'max_tokens' => 1000, 'temperature' => 0.1,
            'prompt_version' => 'product-category-v1',
            'degrade_note' => '本地类目关键词映射/历史选择',
            'biz_type' => 'product',
            'w3_expected_switch' => 'msd_ai_product_publish_enabled / msd_ai_product_cate_enabled（以 W3 实际为准）',
        ]);
        $tasks['product.spec'] = self::planned('product.spec', '规格模板与参数建议', 'product', '1.0.267', [
            'switch_key' => 'msd_ai_product_spec_enabled',
            'timeout' => 15, 'cache_ttl' => 600, 'max_tokens' => 1200, 'temperature' => 0.2,
            'prompt_version' => 'product-spec-v1',
            'degrade_note' => '类目规格模板库/包装单位规则',
            'biz_type' => 'product',
            'w3_expected_switch' => 'msd_ai_product_publish_enabled / msd_ai_product_spec_enabled（以 W3 实际为准）',
        ]);
        $tasks['product.compliance'] = self::planned('product.compliance', '商品合规预检（必填/禁词/类目/图文一致）', 'product', '1.0.267', [
            'switch_key' => 'msd_ai_product_comp_enabled',
            'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 1800, 'temperature' => 0.1,
            'prompt_version' => 'product-compliance-v1',
            'degrade_note' => '本地规则：必填项/禁词/极限词/类目映射',
            'biz_type' => 'product',
            'w3_expected_switch' => 'msd_ai_product_publish_enabled / msd_ai_product_comp_enabled（以 W3 实际为准）',
        ]);
        $tasks['product.extract'] = self::planned('product.extract', '拍图填参（视觉/OCR；W3 现状走现有 PackExtractService 独立链路）', 'product', '1.0.267', [
            'switch_key' => 'msd_ai_product_extract_enabled',
            'global_switch' => true,
            'timeout' => 30, 'cache_ttl' => 600, 'max_tokens' => 1500, 'temperature' => 0.1,
            'prompt_version' => 'product-extract-v1',
            'degrade_note' => '本地 OCR/规则与用户手填；**P0 网关不传图**（图片不出本地；视觉走现有 MeishidaAiService/PackExtractService）',
            'biz_type' => 'product',
            'note' => 'W3 拍图填参当前走现有 /pack/extract + msd_ai_enabled（PackExtractService），与网关互不影响；1.0.268 如需统一再切本 task',
        ]);

        // ---------------- 智能引导「问 AI」（guide.explain；1.0.267，W6.1；独立 route/controller/service）
        $tasks['guide.explain'] = [
            'key' => 'guide.explain',
            'name' => '智能引导「问 AI」解释（每页/步解释 + 动作/教程；静态兜底）',
            'scene' => 'guide',
            'phase' => '1.0.267',
            'status' => 'active',
            'delegate' => null,
            'switch_key' => 'msd_ai_guide_enabled',
            'global_switch' => true,
            'roles' => [],
            'quota' => [
                'enforced' => true,
                'per_user_min' => 10,
                'per_user_day' => 50,
                'per_task_day' => 300,
                'global_day' => 300,
            ],
            'timeout' => 15,
            'cache_ttl' => 600,
            'max_tokens' => 500,
            'temperature' => 0.2,
            'prompt_version' => 'guide-explain-v1',
            'rule_version' => 'guide-20261215',
            'template_version' => 'guide-static-20261215',
            'degrade' => ['mode' => 'static', 'note' => '内置 5 页/步静态解释 + 动作白名单 + 教程深链（引导不依赖模型）'],
            'biz_type' => 'guide',
            'json' => true,
            'handler_class' => '\\app\\common\\services\\meishida\\Ai\\GuideExplainHandler',
        ];

        // ---------------- 后台运营 AI 助手（首批 5 页；2026-12-15，1.0.271）
        // 开关：msd_ai_admin_<config|owner|form|notify>_enabled（默认 0；均 ≤32 字符）
        // 角色白名单（超管+role21，可配 msd_ai_admin_roles）与权限节点（meishida/ai-admin/*）
        // 由 AiAdminAssistService 在进入网关前校验；这里 roles 留空，避免与可配白名单冲突。
        // 网关仍统一负责：总闸/分任务开关、配额限流、日预算、缓存、PII、降级、审计。
        $adminHandler = '\\app\\common\\services\\meishida\\Ai\\AdminAssistHandler';
        $tasks['admin.config'] = [
            'key' => 'admin.config',
            'name' => '后台 AI 助手·运营参数解释与建议（佣金设置等）',
            'scene' => 'admin', 'phase' => '1.0.271', 'status' => 'active', 'delegate' => null,
            'switch_key' => 'msd_ai_admin_config_enabled', 'global_switch' => true, 'roles' => [],
            'quota' => ['enforced' => true, 'per_user_min' => 6, 'per_user_day' => 100, 'per_task_day' => 100, 'global_day' => 300],
            'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 2400, 'temperature' => 0.2,
            'prompt_version' => 'admin-config-v1', 'rule_version' => 'admin-rule-20261215', 'template_version' => 'admin-tpl-20261215',
            'degrade' => ['mode' => 'rules+template', 'note' => '按当前分组/参数项生成确定性解释、危险开关与越界风险提示（不调模型）'],
            'biz_type' => 'admin_config', 'json' => true, 'handler_class' => $adminHandler,
        ];
        $tasks['admin.owner'] = [
            'key' => 'admin.owner',
            'name' => '后台 AI 助手·商户归属/角色绑定解释与建议（只读查库）',
            'scene' => 'admin', 'phase' => '1.0.271', 'status' => 'active', 'delegate' => null,
            'switch_key' => 'msd_ai_admin_owner_enabled', 'global_switch' => true, 'roles' => [],
            'quota' => ['enforced' => true, 'per_user_min' => 6, 'per_user_day' => 100, 'per_task_day' => 100, 'global_day' => 300],
            'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 1800, 'temperature' => 0.2,
            'prompt_version' => 'admin-owner-v1', 'rule_version' => 'admin-rule-20261215', 'template_version' => 'admin-tpl-20261215',
            'degrade' => ['mode' => 'rules+template', 'note' => '后端确定性 lookup/资质/冲突/影响规则清单 + 转移原因模板（不调模型）'],
            'biz_type' => 'admin_owner', 'json' => true, 'handler_class' => $adminHandler,
        ];
        $tasks['admin.form'] = [
            'key' => 'admin.form',
            'name' => '后台 AI 助手·商品代录/编辑（文案/类目/合规/毛利建议）',
            'scene' => 'admin', 'phase' => '1.0.271', 'status' => 'active', 'delegate' => null,
            'switch_key' => 'msd_ai_admin_form_enabled', 'global_switch' => true, 'roles' => [],
            'quota' => ['enforced' => true, 'per_user_min' => 6, 'per_user_day' => 100, 'per_task_day' => 100, 'global_day' => 300],
            'timeout' => 25, 'cache_ttl' => 300, 'max_tokens' => 2600, 'temperature' => 0.35,
            'prompt_version' => 'admin-form-v1', 'rule_version' => 'admin-rule-20261215', 'template_version' => 'admin-tpl-20261215',
            'degrade' => ['mode' => 'rules+template', 'note' => '缺项/合规/毛利（复用 AiPcPriceAssistRules::analyze）规则提示 + 校验修复建议（不调模型）'],
            'biz_type' => 'admin_form', 'json' => true, 'handler_class' => $adminHandler,
        ];
        $tasks['admin.notify'] = [
            'key' => 'admin.notify',
            'name' => '后台 AI 助手·通知配置解释与公告/通知草稿',
            'scene' => 'admin', 'phase' => '1.0.271', 'status' => 'active', 'delegate' => null,
            'switch_key' => 'msd_ai_admin_notify_enabled', 'global_switch' => true, 'roles' => [],
            'quota' => ['enforced' => true, 'per_user_min' => 6, 'per_user_day' => 100, 'per_task_day' => 100, 'global_day' => 300],
            'timeout' => 20, 'cache_ttl' => 300, 'max_tokens' => 1800, 'temperature' => 0.4,
            'prompt_version' => 'admin-notify-v1', 'rule_version' => 'admin-rule-20261215', 'template_version' => 'admin-tpl-20261215',
            'degrade' => ['mode' => 'rules+template', 'note' => '通知渠道/模板缺项确定性清单 + 公告骨架模板（不调模型）'],
            'biz_type' => 'admin_notify', 'json' => true, 'handler_class' => $adminHandler,
        ];
        // admin.image：AI 生图（商品管理配合）——由 AiAdminImageService 直连 DashScope 异步生图（复用
        // MeishidaAiService::textToImage/imageTask）；不走 AiGateway chat 管线，但配额/预算/调用计数复用
        // 网关键（msd_ai_gw_*），审计复用 eb_meishida_ai_task_log（task=admin.image），开关见下。
        $tasks['admin.image'] = [
            'key' => 'admin.image',
            'name' => '后台 AI 生图（商品主图/场景/包装/细节/详情候选图）',
            'scene' => 'admin', 'phase' => '1.0.271', 'status' => 'active', 'delegate' => null,
            'switch_key' => 'msd_ai_admin_image_enabled', 'global_switch' => true, 'roles' => [],
            'quota' => ['enforced' => true, 'per_user_min' => 3, 'per_user_day' => 20, 'per_task_day' => 60, 'global_day' => 100],
            'timeout' => 60, 'cache_ttl' => 0, 'max_tokens' => 0, 'temperature' => 0.0,
            'prompt_version' => 'admin-image-prompt-v1', 'rule_version' => 'admin-image-rule-20261215', 'template_version' => 'admin-image-tpl-20261215',
            'degrade' => ['mode' => 'rules+template', 'note' => '生图不可用/超时/超预算/限流 → 200 degraded + 原因 + “稍后重试或使用已有图片”；不阻断业务'],
            'biz_type' => 'admin_image', 'json' => true, 'handler_class' => null,
            'note' => '由 AiAdminImageService 执行（异步 text2image + 状态轮询/转存）；不经过网关 chat 管线；预算/限流/审计复用网关键',
        ];

        // ---------------- 后续路线（1.0.268 / 1.0.269+，预留）
        $later = [
            'rfq.parse' => ['需求识别（粘贴/口述→结构化）', 'rfq', '1.0.268', 'msd_ai_rfq_parse_enabled', 20, 300, 1800, 0.1, '规则关键词抽取/需求模板', 'rfq'],
            'rfq.guide' => ['发布需求多轮引导', 'rfq', '1.0.268', 'msd_ai_rfq_guide_enabled', 20, 300, 1800, 0.3, '缺项问题模板', 'rfq'],
            'rfq.match' => ['采购需求-供应商匹配建议', 'rfq', '1.0.268', 'msd_ai_rfq_match_enabled', 20, 300, 1800, 0.2, '本地类目/区域匹配规则', 'rfq'],
            'quote.compare' => ['报价对比与议价要点', 'quote', '1.0.268', 'msd_ai_quote_compare_enabled', 20, 300, 1800, 0.2, '报价表结构化对比（纯规则）', 'rfq'],
            'after-sale.assist' => ['售后 AI 判定+双端话术', 'after_sale', '1.0.268', 'msd_ai_after_sale_assist_enabled', 20, 300, 1800, 0.1, '售后规则/证据清单/话术模板', 'after_sale'],
            'cs.reply' => ['客服工作台 AI 回复', 'cs', '1.0.268', 'msd_ai_cs_reply_enabled', 20, 300, 1500, 0.3, 'FAQ/话术模板', 'cs'],
            'merchant.insight' => ['经营诊断卡（只用已有指标）', 'merchant', '1.0.268', 'msd_ai_merchant_insight_enabled', 20, 600, 1500, 0.2, '指标阈值规则+固定模板', 'merchant'],
            'admin.review' => ['后台通用审核助手（商品/认证/售后复用）', 'admin', '1.0.268', 'msd_ai_admin_review_enabled', 20, 600, 2800, 0.1, '规则清单+模板话术', 'review'],
            'ops.content' => ['运营内容/公告/图注草稿', 'ops', '1.0.269', 'msd_ai_ops_content_enabled', 20, 300, 1500, 0.5, '模板骨架+禁词规则', 'content'],
            'tutorial.qa' => ['教程站 RAG 问答（按访问码档位过滤）', 'tutorial', '1.0.269', 'msd_ai_tutorial_qa_enabled', 20, 300, 1500, 0.2, '本地检索/章节深链；答不了转客服', 'tutorial'],
        ];
        foreach ($later as $key => $row) {
            $tasks[$key] = self::planned($key, $row[0], $row[1], $row[2], [
                'switch_key' => $row[3],
                'timeout' => $row[4], 'cache_ttl' => $row[5], 'max_tokens' => $row[6], 'temperature' => $row[7],
                'prompt_version' => $key . '-v1',
                'degrade_note' => $row[8],
                'biz_type' => $row[9],
            ]);
        }
        return $tasks;
    }

    /** 全部非 P0 任务的开关 key 列表（seed/verify/rollback 用；不含 join.review 与既有 msd_ai_enabled） */
    public static function taskSwitchKeys(): array
    {
        $keys = [];
        foreach (self::builtin() as $task => $def) {
            if ($task === 'join.review') continue;
            $keys[] = $def['switch_key'];
        }
        return array_values(array_unique($keys));
    }

    /** 所有由网关 seed 的配置 key（全局预算/单价/上限 + 新任务开关） */
    public static function seededConfigKeys(): array
    {
        return array_merge([
            self::GLOBAL_SWITCH,
            self::BUDGET_KEY,
            self::PRICE_IN_KEY,
            self::PRICE_OUT_KEY,
            self::DAILY_CAP_KEY,
        ], self::taskSwitchKeys());
    }

    /** 默认开关 key 推导（仅用于外部约定/文档；实际映射以 builtin/registerTask 为准） */
    public static function switchKey(string $task): string
    {
        $builtin = self::builtin();
        if (isset($builtin[$task]['switch_key'])) return (string)$builtin[$task]['switch_key'];
        return 'msd_ai_' . str_replace(['.', '-'], '_', $task) . '_enabled';
    }

    public static function normalize(string $task, array $def): array
    {
        $base = [
            'key' => $task,
            'name' => $task,
            'scene' => 'general',
            'phase' => 'custom',
            'status' => 'planned',
            'delegate' => null,
            'switch_key' => self::switchKey($task),
            'global_switch' => true,
            'roles' => [],
            'quota' => self::DEFAULT_QUOTA,
            'timeout' => 20,
            'cache_ttl' => 300,
            'max_tokens' => 2000,
            'temperature' => 0.1,
            'prompt_version' => $task . '-v1',
            'rule_version' => '',
            'template_version' => '',
            'degrade' => ['mode' => 'rules+template', 'note' => ''],
            'biz_type' => '',
            'json' => true,
            'prompt_builder' => null,
            'validator' => null,
            'input_validator' => null,
            'handler_class' => null,
            'note' => '',
        ];
        $merged = array_merge($base, $def);
        $merged['key'] = $task;
        $merged['quota'] = array_merge(self::DEFAULT_QUOTA, is_array($def['quota'] ?? null) ? $def['quota'] : []);
        $merged['roles'] = array_values(array_map('strval', is_array($def['roles'] ?? null) ? $def['roles'] : []));
        if (!is_string($merged['switch_key']) || $merged['switch_key'] === '') $merged['switch_key'] = self::switchKey($task);
        if (strlen($merged['switch_key']) > 32) {
            // config_key 上限 32：显式报错，避免 seed/读取静默失败
            throw new \InvalidArgumentException('switch_key 超过 32 字符: ' . $merged['switch_key']);
        }
        return $merged;
    }

    private static function planned(string $key, string $name, string $scene, string $phase, array $over): array
    {
        $def = array_merge([
            'key' => $key,
            'name' => $name,
            'scene' => $scene,
            'phase' => $phase,
            'status' => 'planned',
            'delegate' => null,
            'switch_key' => 'msd_ai_' . str_replace(['.', '-'], '_', $key) . '_enabled',
            'global_switch' => true,
            'timeout' => 20,
            'cache_ttl' => 300,
            'max_tokens' => 2000,
            'temperature' => 0.1,
            'prompt_version' => $key . '-v1',
            'degrade' => ['mode' => 'rules+template', 'note' => (string)($over['degrade_note'] ?? '')],
            'biz_type' => '',
        ], $over);
        unset($def['degrade_note']);
        return $def;
    }
}
