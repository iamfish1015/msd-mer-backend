<?php
// +----------------------------------------------------------------------
// | 每食达 · AiGateway（W6.1）· task `guide.explain` · 智能引导「问 AI」处理器
// | 职责：
// |   - 内置 5 页 × ≤4 步静态剧本（explain/actions/tutorial），**引导不依赖模型**；
// |   - 入参归一化/校验：page（含别名）、step、question（≤200 字、拒绝 PII）、role；
// |   - prompt_builder / validator / degrade（给网关原生管线调用，复用信封/日志/限流/缓存/PII）；
// |   - 模型只能输出 {explain, action_ids}：explain ≤200 字、人话、不编造、无链接/联系方式；
// |     actions/tutorial 只能来自本类静态白名单（模型不能造链接/按钮文案）；
// |   - compose()/staticResponse() 统一组装接口返回：{explain, actions, tutorial, degraded, cached, degraded_reason, trace_id}。
// | 安全：不读业务数据；不接收/不返回敏感信息；不自动提交/发布/审批；不承诺价格/时效/审核结果。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class GuideExplainHandler
{
    const TUT_BASE = 'https://jc.simadongpin.com/search/?q=';
    const TUT_NOTE = '教程站 A 手册公开；B/C 手册需凭平台运营发放的访问密码';
    const MAX_EXPLAIN = 200;
    const MAX_QUESTION = 200;

    /** 页面别名（guide-mini 现网/历史命名兼容；canonical 以 ADAPTER 为准） */
    const PAGE_ALIASES = [
        'rfq' => 'rfq_publish',
        'rfq-publish' => 'rfq_publish',
        'rfq_publish' => 'rfq_publish',
        'merchant_dashboard' => 'dashboard',
        'merchant-dashboard' => 'dashboard',
        'beta_apply' => 'admin_beta_apply',
        'admin-beta-apply' => 'admin_beta_apply',
        'admin_beta_apply' => 'admin_beta_apply',
        'home' => 'home',
        'supply' => 'supply',
        'dashboard' => 'dashboard',
    ];

    const ROLE_ALIASES = [
        'buyer' => 'buyer', '采购商' => 'buyer', '采购' => 'buyer',
        'merchant' => 'merchant', '商户' => 'merchant', '商家' => 'merchant',
        'admin' => 'admin', 'role21' => 'admin', 'superadmin' => 'admin', '审核员' => 'admin',
        'guest' => 'guest', '游客' => 'guest', '' => 'guest',
    ];

    // ================================================================ 静态剧本（5 页）

    /** @return array<string,array> */
    public static function pages(): array
    {
        $tut = function (string $q, string $title): array {
            return ['title' => $title, 'q' => $q, 'url' => self::TUT_BASE . rawurlencode($q), 'note' => self::TUT_NOTE];
        };
        $tutAction = function (string $q, string $title, string $label): array {
            return ['label' => $label, 'type' => 'tutorial', 'payload' => ['q' => $q, 'title' => $title, 'url' => self::TUT_BASE . rawurlencode($q), 'note' => self::TUT_NOTE]];
        };

        return [
            // ---------------------------------------------------------------- 首页（guide-mini: home）
            'home' => [
                'title' => '首页',
                'tutorial' => $tut('首页', '首页与找货'),
                'steps' => [
                    0 => [
                        'title' => '首页概览',
                        'explain' => '这里是首页：顶部搜品名或规格找货；中间金刚区可进供应大厅、采购大厅；底部「＋」发采购需求或商品，「消息」看报价和订单提醒。',
                        'actions' => ['home_supply', 'home_rfq', 'home_tut'],
                    ],
                    1 => [
                        'title' => '找货',
                        'explain' => '在顶部搜索框输入品名或规格（如「31-40 冻虾仁」），或点金刚区进供应大厅/采购大厅；没找到合适的就发一条采购需求，让厂家主动报价。',
                        'actions' => ['home_supply', 'home_fill', 'home_tut'],
                    ],
                    2 => [
                        'title' => '采购大厅',
                        'explain' => '采购大厅看买家需求、供应大厅看现货；发需求后厂家会主动报价，你可在「我的需求」看报价、比价，收到报价会有站内消息提醒。',
                        'actions' => ['home_supply', 'home_rfq', 'home_tut'],
                    ],
                    3 => [
                        'title' => '底部按钮与我的',
                        'explain' => '底部「＋」发布采购需求或商品；「消息」看报价、订单提醒；「我的」可切换采购/商户身份、重看新手引导。',
                        'actions' => ['home_rfq', 'home_fill', 'home_tut'],
                    ],
                ],
                'actions' => [
                    'home_supply' => ['label' => '去采购大厅', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-cate/supply']],
                    'home_rfq' => ['label' => '发一条采购需求', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-publish/rfq-publish']],
                    'home_fill' => ['label' => '帮我填采购需求', 'type' => 'fill', 'payload' => ['url' => '/pages/meishida-publish/rfq-publish?guide=ai', 'entry' => 'ai_fill', 'page' => 'rfq_publish']],
                    'home_tut' => $tutAction('首页', '首页与找货', '看教程：首页与找货'),
                    'home_ai' => ['label' => '打开 AI 助手', 'type' => 'open_ai', 'payload' => ['entry' => 'ai_assistant', 'page' => 'home']],
                ],
            ],

            // ---------------------------------------------------------------- 采购大厅（guide-mini: supply）
            'supply' => [
                'title' => '采购大厅',
                'tutorial' => $tut('采购大厅', '采购大厅'),
                'steps' => [
                    0 => [
                        'title' => '采购大厅概览',
                        'explain' => '采购大厅顶部可切换「看现货 / 发求购需求」；下方按分类、急采和筛选找货源；点求购卡可去报价或发布自己的采购需求。',
                        'actions' => ['supply_rfq', 'supply_mine', 'supply_tut'],
                    ],
                    1 => [
                        'title' => '看现货 vs 发求购需求',
                        'explain' => '顶部「看现货」按分类逛供应大厅；「发求购需求」发布你的采购需求，让厂家来报价。不会写就点「✦ 智能填单」，粘贴聊天记录自动识别。',
                        'actions' => ['supply_rfq', 'supply_fill', 'supply_tut'],
                    ],
                    2 => [
                        'title' => '分类条 + 急采 + 筛选',
                        'explain' => '分类条按品类快速切换；急采标识优先看能快速发货的货源；筛选可按规格、产地、起订量缩小范围；没合适的就发一条需求。',
                        'actions' => ['supply_rfq', 'supply_fill', 'supply_tut'],
                    ],
                    3 => [
                        'title' => '求购卡与报价',
                        'explain' => '求购卡上点「去报价」可给买家报价；点「我要采购」可发布自己的需求；发需求后厂家报价会以站内消息提醒，可在「我的需求」里比价。',
                        'actions' => ['supply_rfq', 'supply_mine', 'supply_tut'],
                    ],
                ],
                'actions' => [
                    'supply_rfq' => ['label' => '发一条采购需求', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-publish/rfq-publish']],
                    'supply_fill' => ['label' => '帮我填采购需求', 'type' => 'fill', 'payload' => ['url' => '/pages/meishida-publish/rfq-publish?guide=ai', 'entry' => 'ai_fill', 'page' => 'rfq_publish']],
                    'supply_mine' => ['label' => '看我的需求', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-cate/supply?seg=rfq&sub=mine']],
                    'supply_tut' => $tutAction('采购大厅', '采购大厅', '看教程：采购大厅'),
                    'supply_ai' => ['label' => '打开 AI 助手', 'type' => 'open_ai', 'payload' => ['entry' => 'ai_assistant', 'page' => 'supply']],
                ],
            ],

            // ---------------------------------------------------------------- 发布采购需求（guide-mini: rfq → 别名）
            'rfq_publish' => [
                'title' => '发布采购需求',
                'tutorial' => $tut('发布采购需求', '发布采购需求'),
                'steps' => [
                    0 => [
                        'title' => '发布采购需求概览',
                        'explain' => '发布采购需求：写清品名、品类、采购量、收货地 4 项必填；不会写就用「✦ 智能填单」粘贴聊天记录；发布前可预览，发布后收到报价会站内消息提醒。',
                        'actions' => ['rfq_fill', 'rfq_mine', 'rfq_tut'],
                    ],
                    1 => [
                        'title' => '智能填单',
                        'explain' => '把客户原话或聊天记录粘贴到「✦ 智能填单」，本地识别品名、规格、数量、收货地并预填；识别结果可逐项修改，不会自动发布，核对后再提交。',
                        'actions' => ['rfq_fill', 'rfq_ai', 'rfq_tut'],
                    ],
                    2 => [
                        'title' => '必填、预览与发布',
                        'explain' => '核对 4 项必填（品名/品类/采购量/收货地）和补充项，点预览确认后发布；发布成功可在「查看我的需求」跟进报价，收到报价会有站内消息提醒。',
                        'actions' => ['rfq_mine', 'rfq_fill', 'rfq_tut'],
                    ],
                ],
                'actions' => [
                    'rfq_fill' => ['label' => '用智能填单帮我填', 'type' => 'fill', 'payload' => ['url' => '/pages/meishida-publish/rfq-publish?guide=ai', 'entry' => 'ai_fill', 'page' => 'rfq_publish']],
                    'rfq_mine' => ['label' => '看我的需求', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-cate/supply?seg=rfq&sub=mine']],
                    'rfq_tut' => $tutAction('发布采购需求', '发布采购需求', '看教程：发布采购需求'),
                    'rfq_ai' => ['label' => '打开 AI 助手', 'type' => 'open_ai', 'payload' => ['entry' => 'ai_assistant', 'page' => 'rfq_publish']],
                ],
            ],

            // ---------------------------------------------------------------- 商户工作台（guide-mini: dashboard）
            'dashboard' => [
                'title' => '品牌工作台',
                'tutorial' => $tut('商户工作台', '商户工作台'),
                'steps' => [
                    0 => [
                        'title' => '工作台概览',
                        'explain' => '这里是商户工作台：上方看快捷入口（待定价、售后审核、我的订单）和经营数据；任务清单会带你完成发布首个商品、加员工、处理首单/首售后。',
                        'actions' => ['dash_product', 'dash_profile', 'dash_tut'],
                    ],
                    1 => [
                        'title' => '快捷入口与经营数据',
                        'explain' => '快捷入口可直达待定价、售后审核、我的订单；经营数据看今日订单、待处理等概览；三 Tab 默认停在待定价，可切换查看。',
                        'actions' => ['dash_orders', 'dash_product', 'dash_tut'],
                    ],
                    2 => [
                        'title' => '去发布商品',
                        'explain' => '点「发布商品」进入发布页：拍包装图可自动填参，标题/卖点可用 AI 建议；填完必填项和合规预检后提交审核。',
                        'actions' => ['dash_product', 'dash_ai', 'dash_tut'],
                    ],
                    3 => [
                        'title' => '加员工与首单售后',
                        'explain' => '在员工管理用手机号或员工码添加员工，按角色分配权限；首单在「待定价」生成订单，发货后处理售后审核。',
                        'actions' => ['dash_staff', 'dash_orders', 'dash_tut'],
                    ],
                ],
                'actions' => [
                    'dash_product' => ['label' => '去发布商品', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-merchant/merchant-product-edit']],
                    'dash_profile' => ['label' => '完善店铺资料', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-merchant/merchant-profile']],
                    'dash_orders' => ['label' => '去处理订单/售后', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-order/seller-orders']],
                    'dash_staff' => ['label' => '添加员工', 'type' => 'navigate', 'payload' => ['url' => '/pages/meishida-merchant/merchant-staff']],
                    'dash_tut' => $tutAction('商户工作台', '商户工作台', '看教程：商户工作台'),
                    'dash_ai' => ['label' => '打开 AI 助手', 'type' => 'open_ai', 'payload' => ['entry' => 'ai_assistant', 'page' => 'dashboard']],
                ],
            ],

            // ---------------------------------------------------------------- 后台入驻审核台（admin_beta_apply）
            'admin_beta_apply' => [
                'title' => '入驻审核台',
                'tutorial' => $tut('入驻审核', '入驻审核'),
                'steps' => [
                    0 => [
                        'title' => '审核台概览',
                        'explain' => '这里是入驻审核台：列表看申请与统计，点详情看资料和资质；右侧「AI 审核助手」给建议清单、风险和话术，只做建议、不自动通过/驳回，最终由你人工提交。',
                        'actions' => ['adm_ai', 'adm_tut'],
                    ],
                    1 => [
                        'title' => '列表、统计与详情',
                        'explain' => '列表可按状态筛选，统计看今日待审/已处理；点进详情核对主体、类目、资质材料与历史记录；资料不齐可退回补件。',
                        'actions' => ['adm_ai', 'adm_tut'],
                    ],
                    2 => [
                        'title' => '用 AI 审核助手',
                        'explain' => '在详情右侧打开「AI 审核助手」：会给建议结论、置信度、27 项清单、风险、三套话术和内部建议；AI 只建议、不自动提交，话术复制后人工发送。',
                        'actions' => ['adm_ai', 'adm_tut'],
                    ],
                    3 => [
                        'title' => '人工审核与话术',
                        'explain' => '先核对清单中缺失/需核对的项和图片；退回补件用 T02 话术并勾选缺项；驳回需填受控依据与具体说明；通过前确认开通条件，最终由你确认后提交。',
                        'actions' => ['adm_ai', 'adm_tut'],
                    ],
                    4 => [
                        'title' => '首单审核与留痕',
                        'explain' => '每次采纳/覆盖都会记录在审计与时间线；审核后状态、通知和操作日志可追溯；有疑问先看教程或问 AI，不凭空判断资质。',
                        'actions' => ['adm_ai', 'adm_tut'],
                    ],
                ],
                'actions' => [
                    'adm_ai' => ['label' => '打开 AI 审核助手（只建议）', 'type' => 'open_ai', 'payload' => ['entry' => 'beta_apply_ai_panel', 'page' => 'admin_beta_apply']],
                    'adm_tut' => $tutAction('入驻审核', '入驻审核', '看教程：入驻审核'),
                    'adm_list' => ['label' => '回审核列表', 'type' => 'navigate', 'payload' => ['url' => '/admin/meishida/beta-apply']],
                ],
            ],
        ];
    }

    /** @return string[] canonical page ids */
    public static function pageIds(): array
    {
        return array_keys(self::pages());
    }

    /** @return array<string,int> 每页最大 step（含 0 概览） */
    public static function maxSteps(): array
    {
        $out = [];
        foreach (self::pages() as $k => $p) $out[$k] = max(array_keys($p['steps']));
        return $out;
    }

    // ================================================================ 入参归一化/校验

    /**
     * 归一化并严格校验 API/task 入参；非法抛 \InvalidArgumentException（控制器转 400）。
     * @return array{page:string,step:int,question:?string,role:string}
     */
    public static function normalizeRequest(array $raw): array
    {
        $pageRaw = is_scalar($raw['page'] ?? null) ? strtolower(trim((string)$raw['page'])) : '';
        $page = self::PAGE_ALIASES[$pageRaw] ?? '';
        if ($page === '') {
            throw new \InvalidArgumentException('不支持的引导页面（page 需为 home/supply/rfq_publish/dashboard/admin_beta_apply）');
        }
        $pages = self::pages();
        if (!isset($pages[$page])) throw new \InvalidArgumentException('不支持的引导页面');

        $stepRaw = $raw['step'] ?? 0;
        $step = is_numeric($stepRaw) ? (int)$stepRaw : 0;
        if ($step < 0 || !isset($pages[$page]['steps'][$step])) $step = 0;

        $qRaw = $raw['question'] ?? '';
        $question = null;
        if (is_scalar($qRaw)) {
            $q = trim((string)preg_replace('/\s+/u', ' ', (string)$qRaw));
            if ($q !== '') {
                if (mb_strlen($q) > self::MAX_QUESTION) throw new \InvalidArgumentException('问题最多 ' . self::MAX_QUESTION . ' 字');
                $pii = AiPiiGuard::scanPii($q);
                if ($pii) throw new \InvalidArgumentException('请勿输入手机号、证件号、链接、微信号等敏感信息');
                $question = $q;
            }
        } elseif ($qRaw !== null && $qRaw !== '') {
            throw new \InvalidArgumentException('问题格式不正确');
        }

        $roleRaw = is_scalar($raw['role'] ?? null) ? strtolower(trim((string)$raw['role'])) : '';
        $role = self::ROLE_ALIASES[$roleRaw] ?? 'guest';

        return ['page' => $page, 'step' => $step, 'question' => $question, 'role' => $role];
    }

    public static function stepDef(string $page, int $step): array
    {
        $pages = self::pages();
        if (!isset($pages[$page])) throw new \InvalidArgumentException('不支持的引导页面');
        $steps = $pages[$page]['steps'];
        if (!isset($steps[$step])) $step = 0;
        return $steps[$step];
    }

    // ================================================================ 网关 handler 接口

    /** 网关 input_validator（防御性再校验；控制器/服务已校验） */
    public function inputValidator(array $input, array $ctx): void
    {
        self::normalizeRequest($input);
    }

    /** prompt_builder：只给脱敏后的最小上下文（页面/步骤静态事实 + 允许动作 + 问题 + 身份） */
    public function promptBuilder(array $safeInput, array $ctx, array $def): array
    {
        $norm = self::normalizeRequest($safeInput);
        $page = self::pages()[$norm['page']];
        $step = $page['steps'][$norm['step']];
        $actions = [];
        foreach ($step['actions'] as $id) {
            if (!isset($page['actions'][$id])) continue;
            $a = $page['actions'][$id];
            $actions[] = $id . '=' . $a['label'] . '（' . $a['type'] . '）';
        }
        $roleLabel = ['buyer' => '采购商', 'merchant' => '商户', 'admin' => '平台审核员', 'guest' => '访客'][$norm['role']] ?? '访客';
        $facts = "页面：{$page['title']}\n步骤：第{$norm['step']}步 {$step['title']}\n本步静态说明：{$step['explain']}\n可用动作： " . implode('；', $actions) . "\n用户身份：{$roleLabel}";
        $question = $norm['question'] ?? '';

        $system = '你是每食达「智能引导」里的问 AI 助手，像同事带新人一样用大白话解释当前页面/步骤怎么做。'
            . '硬性规则：1) 只输出一个 JSON 对象：{"explain":"...","action_ids":["..."]}，不要 markdown/代码块/多余文字；'
            . '2) explain 不超过 200 个汉字，1–2 句；有用户问题先直接回答问题，没有就解释本步；'
            . '3) 只依据给定事实，不编造价格、时效、审核结果、规则或功能；不确定就写「这个我暂时不确定，建议看教程或联系平台运营」；'
            . '4) 不输出链接、电话、微信号、二维码、邮箱；5) 不承诺审核通过/通过率，不替用户提交、发布、审批或改价；'
            . '6) action_ids 只能从「可用动作」里选 1–2 个，且与问题相关，不得发明新 id。';

        $user = $facts . "\n用户问题：" . ($question !== '' ? $question : '（无，请解释本步怎么做）');
        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /** validator：结构/长度/禁链/夸大承诺校验；action_ids 白名单；返回 {explain, action_ids} */
    public function validator(array $decoded, array $safeInput, array $ctx): array
    {
        $norm = self::normalizeRequest($safeInput);
        $page = self::pages()[$norm['page']];
        $step = $page['steps'][$norm['step']];
        $explain = $decoded['explain'] ?? '';
        if (!is_scalar($explain)) throw new \RuntimeException('explain 格式错误');
        $explain = trim((string)preg_replace('/\s+/u', ' ', (string)$explain));
        $explain = trim($explain, " \t\n\r\"'“”‘’`");
        if ($explain === '') throw new \RuntimeException('explain 为空');
        if (preg_match('#https?://|www\.#i', $explain)) throw new \RuntimeException('explain 不得包含链接');
        if (preg_match('#[\w.+-]+@[\w-]+\.[\w.]+#u', $explain)) throw new \RuntimeException('explain 不得包含邮箱');
        if (preg_match('/(保证|包过|百分百|100%)\s*(通过|过审|成功)/u', $explain)) throw new \RuntimeException('explain 含审核承诺');
        if (AiPiiGuard::scanPii($explain)) throw new \RuntimeException('explain 命中 PII 保护');
        if (mb_strlen($explain) > self::MAX_EXPLAIN) {
            $explain = rtrim(mb_substr($explain, 0, self::MAX_EXPLAIN), "，,。.；;、 ");
        }
        if ($explain === '') throw new \RuntimeException('explain 为空');

        $idsRaw = $decoded['action_ids'] ?? [];
        if (is_string($idsRaw)) $idsRaw = preg_split('/[\s,，]+/u', $idsRaw) ?: [];
        if (!is_array($idsRaw)) $idsRaw = [];
        $allowed = $step['actions'];
        $ids = [];
        foreach ($idsRaw as $id) {
            $id = is_scalar($id) ? (string)$id : '';
            if ($id !== '' && in_array($id, $allowed, true) && !in_array($id, $ids, true)) $ids[] = $id;
        }
        // 模型未选/全非法 → 用本步默认全部动作；模型显式选择 → 最多 2 个（引导页 1–2 个可执行按钮）
        if (!$ids) {
            $ids = $allowed;
        } else {
            $ids = array_slice($ids, 0, 2);
        }

        return ['explain' => $explain, 'action_ids' => array_values($ids)];
    }

    /** degrade：静态解释 + 本步静态动作（任何模型失败/限流/预算/开关外的降级都走这里） */
    public function degrade(array $safeInput, array $ctx, string $reason): array
    {
        $norm = self::normalizeRequest($safeInput);
        $step = self::pages()[$norm['page']]['steps'][$norm['step']];
        return ['explain' => $step['explain'], 'action_ids' => $step['actions'], 'fallback' => true];
    }

    // ================================================================ 响应组装

    /**
     * 把网关 data（{explain, action_ids}）或静态降级组装为接口返回。
     * @return array{explain:string,actions:array,tutorial:array,degraded:bool,cached:bool,degraded_reason:?string,trace_id:string}
     */
    public static function compose(array $data, array $norm, bool $degraded, bool $cached, string $reason = '', string $traceId = ''): array
    {
        $page = self::pages()[$norm['page']] ?? null;
        if ($page === null) throw new \InvalidArgumentException('不支持的引导页面');
        $step = $page['steps'][$norm['step']] ?? $page['steps'][0];
        $ids = [];
        foreach ((array)($data['action_ids'] ?? []) as $id) {
            $id = is_scalar($id) ? (string)$id : '';
            if ($id !== '' && isset($page['actions'][$id]) && !in_array($id, $ids, true)) $ids[] = $id;
        }
        if (!$ids) $ids = $step['actions'];
        $actions = [];
        foreach (array_slice($ids, 0, 3) as $id) {
            $a = $page['actions'][$id];
            $actions[] = ['label' => $a['label'], 'type' => $a['type'], 'payload' => $a['payload']];
        }
        $explain = trim((string)($data['explain'] ?? ''));
        if ($explain === '') $explain = $step['explain'];
        if (mb_strlen($explain) > self::MAX_EXPLAIN) $explain = rtrim(mb_substr($explain, 0, self::MAX_EXPLAIN), "，,。.；;、 ");
        return [
            'explain' => $explain,
            'actions' => $actions,
            'tutorial' => $page['tutorial'],
            'degraded' => $degraded,
            'cached' => $cached,
            'degraded_reason' => $reason !== '' ? $reason : null,
            'trace_id' => $traceId,
        ];
    }

    /** 纯静态降级（开关 0/非法错误/兜底）；不进模型 */
    public static function staticResponse(array $norm, string $reason, string $traceId = ''): array
    {
        $step = self::stepDef($norm['page'], (int)$norm['step']);
        return self::compose(['explain' => $step['explain'], 'action_ids' => $step['actions']], $norm, true, false, $reason, $traceId);
    }
}
