<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台运营 AI 助手（首批 5 页）· AiGateway 任务处理器
// | 任务：admin.config / admin.owner / admin.form / admin.notify
// | 职责：
// |   - inputValidator / promptBuilder / validator / degrade（给网关原生管线调用）；
// |   - compose()：把模型/降级 data 统一收口为接口响应（兼容任务书与审计 §4.5 字段：
// |     summary+explain、items[title/detail/suggestion/confidence/apply_path + advice/recommended/apply_to]、
// |     risks+warnings、draft{fields}、degraded/cached/trace_id/task）；
// | 安全：
// |   - 只读/建议/草稿：不写任何业务表/配置/归属/商品/公告；不自动保存/提交/发送；
// |   - prompt 仅渲染「中文标签+当前值+业务摘要」，绝不输出 config_key/group_key/表名/uid/mer_id/手机号/昵称明文/模板ID；
// |   - apply_path 只来自服务端白名单/前端回显；模型不能直接指定回填路径；
// |   - 可回填值与草稿逐字段校验（范围/类型/枚举/PII/链接），校验不过则丢弃（不预填）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class AdminAssistHandler
{
    const DISCLAIMER = 'AI 建议，仅供参考 · 最终由人工确认 · 不自动提交';
    const MAX_SUMMARY = 160;
    const MAX_ITEMS = 8;
    const MAX_RISKS = 6;

    const TASKS = ['admin.config', 'admin.owner', 'admin.form', 'admin.notify'];

    const PAGES = [
        'admin.config' => ['commission'],
        'admin.owner' => ['merchant-owner', 'role-binding'],
        'admin.form' => ['product-form'],
        'admin.notify' => ['notice', 'notification'],
    ];

    private static function modeLabel(string $mode): string
    {
        if ($mode === 'explain') return 'explain（只读解释，不给可回填值/草稿）';
        if ($mode === 'draft') return 'draft（建议 + 可回填草稿）';
        return 'suggest（建议，可给可回填值）';
    }

    // ================================================================ 网关 handler 接口

    public function inputValidator(array $input, array $ctx): void
    {
        $task = (string)($input['task'] ?? '');
        if (!in_array($task, self::TASKS, true)) throw new \InvalidArgumentException('task 不合法');
        $page = (string)($input['page'] ?? '');
        if (!isset(self::PAGES[$task]) || !in_array($page, self::PAGES[$task], true)) {
            throw new \InvalidArgumentException('page 与 task 不匹配');
        }
        $mode = (string)($input['mode'] ?? '');
        if (!in_array($mode, ['explain', 'suggest', 'draft'], true)) throw new \InvalidArgumentException('mode 不合法');
        if (!is_array($input['context'] ?? null)) throw new \InvalidArgumentException('context 格式错误');
    }

    public function promptBuilder(array $safeInput, array $ctx, array $def): array
    {
        $task = (string)($safeInput['task'] ?? ($def['key'] ?? ''));
        $page = (string)($safeInput['page'] ?? '');
        $mode = (string)($safeInput['mode'] ?? 'suggest');
        $facts = is_array($safeInput['context'] ?? null) ? $safeInput['context'] : [];
        $question = AiPiiGuard::safeText((string)($safeInput['question'] ?? ''), 200);
        $modeTxt = self::modeLabel($mode);

        if ($task === 'admin.config') {
            $sys = '你是每食达后台运营的 AI 助手，位于「运营参数设置」页，只做解释/建议/草稿，不自动保存、不提交、不改配置。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 只依据给定参数事实（中文名、当前值、类型、范围、默认值、影响说明、业务摘要）回答，不编造参数、不编造业务数据、不承诺收益；不确定就写「请人工确认」；'
                . '2) 不得输出任何内部键名、表名、代码路径、链接、电话、微信号、邮箱、证件号、银行卡号；'
                . '3) 只输出一个 JSON 对象，不要 markdown/代码块/多余文字；结构：'
                . '{"summary":"≤100字一句话结论","items":[{"label":"必须是给定参数名/分组名之一","title":"≤24字","detail":"≤120字：这项是什么、影响什么","suggestion":"≤80字建议（推荐值/区间/保持）","suggested_value":"可选：可回填的具体值（仅数字/开关/短文本；不确定则省略）","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}]}；'
                . '4) items 最多 8 条；label 只能取给定参数名/分组名（不要自造参数）；'
                . '5) explain 模式只解释，不输出 suggested_value；suggest 模式给建议；draft 模式对能安全回填的参数给出 suggested_value（必须在给定范围/类型内，开关只给 0 或 1）；'
                . '6) 危险开关/总开关/影响面大的参数必须给出风险提示；未给范围时不要臆造数值区间。';
            $payload = [
                'view' => (string)($facts['view'] ?? ''),
                'group' => (string)($facts['group_label'] ?? ''),
                'items' => array_map(function ($it) {
                    return [
                        '参数名' => (string)$it['label'],
                        '当前值' => (string)$it['value'],
                        '单位' => (string)$it['unit'],
                        '类型' => self::typeLabel((string)$it['type']),
                        '允许范围' => (string)$it['range'],
                        '默认值' => (string)$it['default'],
                        '所属分组' => (string)$it['group'],
                        '影响说明' => (string)$it['impact'],
                        '高风险' => !empty($it['danger']) ? '是' : '否',
                    ];
                }, array_values((array)($facts['items'] ?? []))),
                'groups' => array_map(function ($g) {
                    return ['分组' => (string)$g['label'], '参数数量' => (int)$g['count'], '示例参数' => (array)($g['sample_labels'] ?? [])];
                }, array_values((array)($facts['groups'] ?? []))),
                '业务摘要' => (array)($facts['business'] ?? []),
                '页面说明' => (string)($facts['page_summary'] ?? ''),
                '用户问题' => $question,
            ];
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '参数事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }

        if ($task === 'admin.owner') {
            $scene = (string)($facts['scene'] ?? 'merchant_owner');
            $sys = '你是每食达后台运营的 AI 助手，位于「' . ($scene === 'role_binding' ? '分润角色绑定' : '商户归属') . '」场景，只做只读解释、建议与原因草稿，不自动保存、不写归属、不写绑定。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 只依据给定事实（商户、当前归属、目标、确定性规则校验结果、候选对比、影响统计）解释，不编造、不猜测任何用户ID/商户ID/归属人/订单数；不确定就写「请人工确认」；'
                . '2) 不得输出手机号、真实姓名、链接、证件号、银行卡号、税号；候选只可用给定代号（如 C1）与脱敏称呼；'
                . '3) 只输出一个 JSON 对象，不要 markdown/代码块/多余文字；结构：'
                . '{"summary":"≤100字一句话结论","items":[{"title":"≤24字","detail":"≤120字","suggestion":"≤80字可选","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}],"draft":{"transfer_reason":"≤200字","remark":"≤120字"}}；'
                . '4) items 最多 6 条，覆盖规则校验、候选对比、影响；risks 聚焦不通过/需确认项；'
                . '5) 规则结果中「不通过」必须明确指出并建议先修正；「需确认」提示风险；不得替用户选定候选或编造归属人；'
                . '6) 仅当模式为 draft、场景为商户归属、且目标归属与当前不同（或需填写原因）时输出 draft.transfer_reason（人工可改，不写库）；角色绑定场景不要输出 draft；explain 模式不要输出 draft；'
                . '7) draft 只写业务原因，不写手机号/姓名全名/外部链接。';
            $payload = $facts;
            unset($payload['apply_path'], $payload['apply_paths']);
            $payload['用户问题'] = $question;
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '事实与确定性规则结果（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }

        if ($task === 'admin.form') {
            $sys = '你是每食达后台「商品代录/编辑」长表单的 AI 助手，只做文案/类目/合规/毛利建议与草稿，不自动保存、不提交审核、不改价。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 只依据给定表单快照、校验问题、已计算的毛利分析/参考区间回答；不编造规格、产地、资质、证照、行业价，不承诺审核通过或收益；不确定就写「请人工确认」；'
                . '2) 不得输出图片URL、视频链接、手机号、微信号、证件号、银行卡号、外部链接；'
                . '3) 只输出一个 JSON 对象，不要 markdown/代码块/多余文字；结构：'
                . '{"summary":"≤100字一句话结论","items":[{"field":"store_name|store_info|keyword|cate_code|content_text|images_main|delivery_way|compliance|tiers|cost|min_price|ot_price|general","title":"≤24字","detail":"≤120字","suggestion":"≤80字","suggested_value":"可选：仅文案/分类可回填","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}]}；'
                . '4) items 最多 8 条；文案建议必须贴合已有商品信息，信息不足就提示补充，不凭空编造；'
                . '5) 分类建议只能从给定「分类候选」里选：suggested_value 填候选 code，title 写中文分类名；候选为空时不要给 cate_code 的 suggested_value；'
                . '6) 价格类只基于给定成本/毛利/参考做解释与风险提示，不要输出新价格（suggested_value 仅允许 store_name/store_info/keyword/content_text/cate_code）；'
                . '7) explain 模式不输出 suggested_value；draft 模式才对可安全回填的文案/分类给出 suggested_value（文案须≤字段上限，不含虚构事实）；'
                . '8) 必须覆盖给定「校验问题」的修复建议与缺项/合规/毛利风险。';
            $payload = [
                '表单快照' => (array)($facts['form'] ?? []),
                '毛利与四类档位价分析' => $facts['price'] ?? null,
                '校验问题' => (array)($facts['errors'] ?? []),
                '是否编辑' => !empty($facts['is_edit']),
                '用户问题' => $question,
            ];
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '表单快照/校验/毛利事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }

        // admin.notify
        $view = (string)($facts['view'] ?? 'notice');
        if ($view === 'notification') {
            $sys = '你是每食达后台「消息配置」的 AI 助手，解释通知/订阅配置含义、缺什么、发送对象/渠道/开关影响；不自动改配置、不发送。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 只依据给定统计与通知行事实回答，不编造配置项、模板ID、发送量或政策；不确定就写「请人工确认」；'
                . '2) 不得输出任何内部键名、模板ID、表名、链接、电话、微信号、邮箱；'
                . '3) 只输出一个 JSON 对象，不要 markdown/代码块/多余文字；结构：'
                . '{"summary":"≤100字一句话结论","items":[{"title":"≤24字","detail":"≤120字","suggestion":"≤80字","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}],"draft":{"title":"≤100字","content":"≤500字","link":"站内路径或空"}}；'
                . '4) items 最多 8 条，须覆盖渠道总览（站内消息/公众号模板消息/小程序订阅消息/短信）、模板未配置/短信计费/未启用渠道等具体待处理项；'
                . '5) explain 只解释；suggest/draft 给建议（如先配模板再开启渠道）；draft 模式可给一条面向用户的公告/通知草稿（title/content，人工复制到公告发布，不自动发送），explain/suggest 不输出 draft；'
                . '6) 草稿不含手机号/微信号/二维码/外部链接/绝对化承诺。';
            $payload = [
                '统计' => (array)($facts['analysis'] ?? []),
                '通知列表' => (array)($facts['rows'] ?? []),
                '用户问题' => $question,
            ];
            $payload['统计'] = $facts['analysis'] ?? [];
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '消息配置事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }
        $sys = '你是每食达后台「公告发布」的 AI 助手，负责解释当前公告信息并生成/优化公告草稿；人工编辑后自行发布，不自动发送。'
            . '当前模式：' . $modeTxt . '。'
            . '硬性规则：1) 只依据给定公告信息与用户主题起草/优化，不编造活动、时间、金额、政策或承诺；不确定就写「请人工确认」；'
            . '2) 不得输出手机号、微信号、二维码、邮箱、外部链接、证件号；跳转链接只允许站内路径（以 / 开头）或空；'
            . '3) 只输出一个 JSON 对象，不要 markdown/代码块/多余文字；结构：'
            . '{"summary":"≤100字一句话结论","items":[{"field":"title|content|link|type|audience|compliance|general","title":"≤24字","detail":"≤120字","suggestion":"≤80字","suggested_value":"可选：仅 title/content/link","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}],"draft":{"title":"≤100字","content":"≤500字","link":"站内路径或空"}}；'
            . '4) items 最多 6 条；公告面向平台用户，语气正式清晰；标题≤100字、正文≤500字；'
            . '5) explain 模式只解释、不输出 suggested_value/draft；suggest 模式给建议；draft 模式必须输出 draft（可基于现有内容优化，或按用户主题起草；无法确定的事实用【待补充】占位，不要编造）；'
            . '6) 发布前提醒人工核对时间、范围、链接与敏感词；不得出现「保证/百分百/最」等绝对化承诺。';
        $payload = [
            '公告信息' => (array)($facts['announcement'] ?? []),
            '发布统计' => (array)($facts['stats'] ?? []),
            '用户主题/问题' => $question,
        ];
        return [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => '公告事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
        ];
    }

    public function validator(array $decoded, array $safeInput, array $ctx): array
    {
        $task = (string)($safeInput['task'] ?? '');
        $facts = is_array($safeInput['context'] ?? null) ? $safeInput['context'] : [];
        $mode = (string)($safeInput['mode'] ?? 'suggest');
        if ($task === 'admin.config') return self::validateConfig($decoded, $facts, $mode);
        if ($task === 'admin.owner') return self::validateOwner($decoded, $facts, $mode);
        if ($task === 'admin.form') return self::validateForm($decoded, $facts, $mode);
        if ($task === 'admin.notify') return self::validateNotify($decoded, $facts, $mode);
        throw new \RuntimeException('任务未实现');
    }

    public function degrade(array $safeInput, array $ctx, string $reason): array
    {
        $task = (string)($safeInput['task'] ?? '');
        $facts = is_array($safeInput['context'] ?? null) ? $safeInput['context'] : [];
        $mode = (string)($safeInput['mode'] ?? 'suggest');
        try {
            return AdminAssistRules::fallbackData($task, $facts, $mode);
        } catch (\Throwable $e) {
            return [
                'summary' => 'AI 暂不可用，请按页面规则提示人工核对（可稍后重试）。',
                'items' => [['title' => 'AI 暂不可用', 'detail' => '模型或规则服务暂不可用，未生成建议；请人工核对当前页面信息。', 'suggestion' => '请稍后重试或人工处理。', 'confidence' => null]],
                'risks' => [],
                'draft' => null,
            ];
        }
    }

    // ================================================================ 模型输出校验（各任务）

    private static function clean($v, int $max = 120): string
    {
        if (!is_scalar($v)) return '';
        $s = (string)$v;
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        $s = preg_replace('/\s+/u', ' ', (string)$s);
        $s = trim((string)$s, " \t\n\r\"'“”‘’`");
        $s = preg_replace('/^```(?:json)?|```$/i', '', $s);
        $s = AiPiiGuard::redactText((string)$s);
        if (mb_strlen($s) > $max) $s = rtrim(mb_substr($s, 0, $max), "，,。.；;、 ");
        return trim((string)$s);
    }

    private static function cleanSummary($v): string
    {
        return self::clean($v, self::MAX_SUMMARY);
    }

    private static function conf($v): ?float
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v)) return null;
        $f = (float)$v;
        if ($f > 1.0 && $f <= 100.0) $f = $f / 100.0;
        if ($f < 0.0 || $f > 1.0) return null;
        return round($f, 2);
    }

    private static function cleanRisks($raw): array
    {
        $out = [];
        if (!is_array($raw)) return $out;
        foreach ($raw as $r) {
            if (count($out) >= self::MAX_RISKS) break;
            if (is_string($r)) {
                $t = self::clean($r, 24);
                if ($t === '') continue;
                $out[] = ['title' => $t, 'detail' => '', 'level' => 'medium'];
                continue;
            }
            if (!is_array($r)) continue;
            $title = self::clean($r['title'] ?? $r['name'] ?? '', 24);
            $detail = self::clean($r['detail'] ?? $r['message'] ?? '', 100);
            if ($title === '' && $detail === '') continue;
            if ($title === '') $title = mb_substr($detail, 0, 24);
            $level = strtolower((string)($r['level'] ?? 'medium'));
            if (!in_array($level, ['high', 'medium', 'low'], true)) $level = 'medium';
            $out[] = ['title' => $title, 'detail' => $detail, 'level' => $level];
        }
        return $out;
    }

    private static function typeLabel(string $type): string
    {
        $map = ['switch' => '开关', 'number' => '数值', 'percent' => '百分比', 'text' => '文本', 'json' => '结构化内容', 'enum' => '选项'];
        return $map[$type] ?? '参数';
    }

    private static function matchLabel(string $label, array $labels): ?string
    {
        $label = self::clean($label, 60);
        if ($label === '') return null;
        if (isset($labels[$label])) return $label;
        foreach ($labels as $l => $_) {
            if (preg_replace('/\s+/u', '', (string)$l) === preg_replace('/\s+/u', '', $label)) return (string)$l;
        }
        $hits = [];
        foreach ($labels as $l => $_) {
            $l = (string)$l;
            if ($l === '通用' || $l === '') continue;
            if (mb_strpos($l, $label) !== false || mb_strpos($label, $l) !== false) $hits[] = $l;
        }
        return count($hits) === 1 ? $hits[0] : null;
    }

    private static function validateConfig(array $d, array $facts, string $mode): array
    {
        $labels = [];
        foreach ((array)($facts['items'] ?? []) as $it) $labels[(string)$it['label']] = true;
        foreach ((array)($facts['groups'] ?? []) as $g) $labels[(string)$g['label']] = true;
        if (($facts['group_label'] ?? '') !== '') $labels[(string)$facts['group_label']] = true;
        $labels['通用'] = true;

        $summary = self::cleanSummary($d['summary'] ?? '');
        $items = [];
        foreach ((array)($d['items'] ?? []) as $raw) {
            if (count($items) >= self::MAX_ITEMS) break;
            if (!is_array($raw)) continue;
            $labelRaw = self::clean($raw['label'] ?? $raw['name'] ?? '', 60);
            $title = self::clean($raw['title'] ?? '', 40);
            $matched = self::matchLabel($labelRaw !== '' ? $labelRaw : $title, $labels);
            if ($matched === null) continue; // 丢弃编造/不存在的参数项
            $detail = self::clean($raw['detail'] ?? $raw['advice'] ?? '', 220);
            $sugg = self::clean($raw['suggestion'] ?? $raw['recommended'] ?? '', 120);
            $sv = $raw['suggested_value'] ?? null;
            if (is_array($sv) || is_object($sv)) $sv = null;
            if (is_bool($sv)) $sv = $sv ? '1' : '0';
            if (is_scalar($sv)) $sv = trim((string)$sv);
            if (!is_string($sv) || $sv === '' || mb_strlen($sv) > 120) $sv = null;
            if ($mode === 'explain') $sv = null;
            if ($detail === '') $detail = $sugg !== '' ? $sugg : '请结合当前值与影响说明人工核对。';
            $items[] = [
                'label' => $matched,
                'title' => $title !== '' ? $title : $matched,
                'detail' => $detail,
                'suggestion' => $sugg,
                'suggested_value' => $sv,
                'confidence' => self::conf($raw['confidence'] ?? null),
            ];
        }
        $risks = self::cleanRisks($d['risks'] ?? []);
        if (!$items && !$risks) throw new \RuntimeException('模型输出缺少有效参数项');
        if ($summary === '') $summary = $items ? (string)$items[0]['title'] : '已生成规则提示，请人工核对。';
        return ['summary' => $summary, 'items' => $items, 'risks' => $risks];
    }

    private static function cleanDraftText($v, int $max): string
    {
        if (!is_scalar($v)) return '';
        $raw = trim((string)$v);
        if ($raw === '') return '';
        if (AiPiiGuard::scanPii($raw)) return '';
        if (preg_match('#https?://|www\.#i', $raw)) return '';
        $s = self::clean($raw, $max);
        return $s;
    }

    private static function validateOwner(array $d, array $facts, string $mode): array
    {
        $summary = self::cleanSummary($d['summary'] ?? '');
        $items = [];
        foreach ((array)($d['items'] ?? []) as $raw) {
            if (count($items) >= 6) break;
            if (!is_array($raw)) continue;
            $title = self::clean($raw['title'] ?? '', 40);
            $detail = self::clean($raw['detail'] ?? $raw['advice'] ?? '', 220);
            if ($title === '' && $detail === '') continue;
            if ($title === '') $title = mb_substr($detail, 0, 24);
            if ($detail === '') $detail = $title;
            $items[] = [
                'title' => $title,
                'detail' => $detail,
                'suggestion' => self::clean($raw['suggestion'] ?? '', 120),
                'confidence' => self::conf($raw['confidence'] ?? null),
            ];
        }
        $risks = self::cleanRisks($d['risks'] ?? []);
        $draft = null;
        if ($mode === 'draft' && ($facts['scene'] ?? '') === 'merchant_owner' && is_array($d['draft'] ?? null)) {
            $tr = self::cleanDraftText($d['draft']['transfer_reason'] ?? '', 200);
            $rm = self::cleanDraftText($d['draft']['remark'] ?? '', 120);
            if ($tr !== '' || $rm !== '') {
                $draft = [];
                if ($tr !== '') $draft['transfer_reason'] = $tr;
                if ($rm !== '') $draft['remark'] = $rm;
            }
        }
        if (!$items && !$risks && !$draft) throw new \RuntimeException('模型输出缺少有效解释/风险');
        if ($summary === '') $summary = $items ? (string)$items[0]['title'] : '已生成规则提示，请人工核对。';
        return ['summary' => $summary, 'items' => $items, 'risks' => $risks, 'draft' => $draft];
    }

    private static function validateForm(array $d, array $facts, string $mode): array
    {
        $fields = array_keys(AdminAssistRules::FORM_FIELDS);
        $summary = self::cleanSummary($d['summary'] ?? '');
        $items = [];
        foreach ((array)($d['items'] ?? []) as $raw) {
            if (count($items) >= self::MAX_ITEMS) break;
            if (!is_array($raw)) continue;
            $field = self::clean($raw['field'] ?? '', 24);
            if (!in_array($field, $fields, true)) continue;
            $title = self::clean($raw['title'] ?? '', 40);
            $detail = self::clean($raw['detail'] ?? $raw['advice'] ?? '', 220);
            if ($title === '' && $detail === '') continue;
            if ($title === '') $title = AdminAssistRules::FORM_FIELDS[$field];
            if ($detail === '') $detail = $title;
            $sv = $raw['suggested_value'] ?? null;
            if (is_array($sv) || is_object($sv)) $sv = null;
            if (is_bool($sv)) $sv = $sv ? '1' : '0';
            if (is_scalar($sv)) $sv = trim((string)$sv);
            if (!is_string($sv) || $sv === '' || mb_strlen($sv) > 2000) $sv = null;
            if ($mode === 'explain') $sv = null;
            $items[] = [
                'field' => $field,
                'title' => $title,
                'detail' => $detail,
                'suggestion' => self::clean($raw['suggestion'] ?? '', 120),
                'suggested_value' => $sv,
                'confidence' => self::conf($raw['confidence'] ?? null),
            ];
        }
        $risks = self::cleanRisks($d['risks'] ?? []);
        if (!$items && !$risks) throw new \RuntimeException('模型输出缺少有效建议');
        if ($summary === '') $summary = $items ? (string)$items[0]['title'] : '已生成规则提示，请人工核对。';
        return ['summary' => $summary, 'items' => $items, 'risks' => $risks];
    }

    private static function validateNotify(array $d, array $facts, string $mode): array
    {
        $view = (string)($facts['view'] ?? 'notice');
        $summary = self::cleanSummary($d['summary'] ?? '');
        $items = [];
        if ($view === 'notification') {
            foreach ((array)($d['items'] ?? []) as $raw) {
                if (count($items) >= self::MAX_ITEMS) break;
                if (!is_array($raw)) continue;
                $title = self::clean($raw['title'] ?? '', 40);
                $detail = self::clean($raw['detail'] ?? $raw['advice'] ?? '', 220);
                if ($title === '' && $detail === '') continue;
                if ($title === '') $title = mb_substr($detail, 0, 24);
                if ($detail === '') $detail = $title;
                $items[] = [
                    'title' => $title,
                    'detail' => $detail,
                    'suggestion' => self::clean($raw['suggestion'] ?? '', 120),
                    'confidence' => self::conf($raw['confidence'] ?? null),
                ];
            }
            $risks = self::cleanRisks($d['risks'] ?? []);
            $draft = null;
            if ($mode === 'draft' && is_array($d['draft'] ?? null)) {
                $t = self::cleanDraftText($d['draft']['title'] ?? '', 100);
                $c = self::cleanDraftText($d['draft']['content'] ?? '', 500);
                if ($t !== '' || $c !== '') {
                    $draft = ['title' => $t, 'content' => $c, 'link' => ''];
                }
            }
            if (!$items && !$risks && !$draft) throw new \RuntimeException('模型输出缺少有效解释');
            if ($summary === '') $summary = $items ? (string)$items[0]['title'] : '已生成规则提示，请人工核对。';
            return ['summary' => $summary, 'items' => $items, 'risks' => $risks, 'draft' => $draft];
        }

        // 公告页
        $allowed = ['title', 'content', 'link', 'type', 'audience', 'compliance', 'general'];
        foreach ((array)($d['items'] ?? []) as $raw) {
            if (count($items) >= 6) break;
            if (!is_array($raw)) continue;
            $field = self::clean($raw['field'] ?? '', 20);
            if (!in_array($field, $allowed, true)) $field = 'general';
            $title = self::clean($raw['title'] ?? '', 40);
            $detail = self::clean($raw['detail'] ?? $raw['advice'] ?? '', 220);
            if ($title === '' && $detail === '') continue;
            if ($title === '') $title = '公告建议';
            if ($detail === '') $detail = $title;
            $sv = $raw['suggested_value'] ?? null;
            if (is_array($sv) || is_object($sv)) $sv = null;
            if (is_scalar($sv)) $sv = trim((string)$sv);
            if (!is_string($sv) || $sv === '' || mb_strlen($sv) > 500) $sv = null;
            if ($mode === 'explain') $sv = null;
            $items[] = [
                'field' => $field,
                'title' => $title,
                'detail' => $detail,
                'suggestion' => self::clean($raw['suggestion'] ?? '', 120),
                'suggested_value' => $sv,
                'confidence' => self::conf($raw['confidence'] ?? null),
            ];
        }
        $risks = self::cleanRisks($d['risks'] ?? []);
        $draft = null;
        if ($mode === 'draft' && is_array($d['draft'] ?? null)) {
            $t = self::cleanDraftText($d['draft']['title'] ?? '', 100);
            $c = self::cleanDraftText($d['draft']['content'] ?? '', 500);
            $l = self::clean($d['draft']['link'] ?? '', 255);
            if ($l !== '' && (strpos($l, '/') !== 0 || preg_match('#^https?://|^//#i', $l) || preg_match('/\s/u', $l))) $l = '';
            if ($t !== '' || $c !== '') {
                $draft = ['title' => $t, 'content' => $c, 'link' => $l];
            }
        }
        if (!$items && !$risks && !$draft) throw new \RuntimeException('模型输出缺少有效内容');
        if ($summary === '') $summary = $items ? (string)$items[0]['title'] : '已生成规则提示，请人工核对。';
        return ['summary' => $summary, 'items' => $items, 'risks' => $risks, 'draft' => $draft];
    }

    // ================================================================ 统一收口 compose

    /**
     * @param array $meta trace_id/degraded/cached/degraded_reason/model/tokens/latency
     * @return array 接口 data（兼容任务书 + 审计 §4.5 字段名）
     */
    public static function compose(string $task, string $page, string $mode, array $facts, array $data, array $meta = []): array
    {
        $items = [];
        $draftFields = [];
        $draftRaw = is_array($data['draft'] ?? null) ? $data['draft'] : null;

        if ($task === 'admin.config') {
            $byLabel = [];
            foreach ((array)($facts['items'] ?? []) as $it) $byLabel[(string)$it['label']] = $it;
            foreach ((array)($data['items'] ?? []) as $it) {
                if (!is_array($it)) continue;
                $label = (string)($it['label'] ?? $it['title'] ?? '');
                $fact = $byLabel[$label] ?? null;
                $apply = $fact ? (string)($fact['apply_path'] ?? '') : '';
                $recommended = null;
                if ($fact && $mode !== 'explain' && array_key_exists('suggested_value', $it) && $it['suggested_value'] !== null) {
                    $recommended = AdminAssistRules::validateConfigSuggestedValue($fact, $it['suggested_value']);
                }
                $item = self::item((string)($it['title'] ?? $label), (string)($it['detail'] ?? ''), (string)($it['suggestion'] ?? ''), $it['confidence'] ?? null, $apply !== '' ? $apply : null, $recommended);
                $item['label'] = $label;
                $items[] = $item;
                if ($recommended !== null && $apply !== '' && $mode === 'draft') {
                    $draftFields[] = ['apply_path' => $apply, 'apply_to' => $apply, 'label' => (string)($it['title'] ?? $label), 'value' => $recommended];
                }
            }
        } elseif ($task === 'admin.owner') {
            foreach ((array)($data['items'] ?? []) as $it) {
                if (!is_array($it)) continue;
                $items[] = self::item((string)($it['title'] ?? '提示'), (string)($it['detail'] ?? ''), (string)($it['suggestion'] ?? ''), $it['confidence'] ?? null, null, null);
            }
            if ($mode === 'draft' && ($facts['scene'] ?? '') === 'merchant_owner' && $draftRaw) {
                $tr = self::cleanDraftText($draftRaw['transfer_reason'] ?? '', 200);
                $rm = self::cleanDraftText($draftRaw['remark'] ?? '', 120);
                if ($tr !== '') $draftFields[] = ['apply_path' => 'transfer_reason', 'apply_to' => 'transfer_reason', 'label' => '转移原因', 'value' => $tr];
                if ($rm !== '') $draftFields[] = ['apply_path' => 'remark', 'apply_to' => 'remark', 'label' => '备注', 'value' => $rm];
            }
        } elseif ($task === 'admin.form') {
            $paths = (array)($facts['apply_paths'] ?? []);
            $candidates = [];
            foreach ((array)($facts['form']['cate']['candidates'] ?? []) as $c) $candidates[(string)$c['code']] = (string)$c['label'];
            foreach ((array)($data['items'] ?? []) as $it) {
                if (!is_array($it)) continue;
                $field = (string)($it['field'] ?? 'general');
                if (!isset(AdminAssistRules::FORM_FIELDS[$field])) $field = 'general';
                $apply = (string)($paths[$field] ?? '');
                $recommended = null;
                if ($mode !== 'explain' && array_key_exists('suggested_value', $it) && $it['suggested_value'] !== null && $it['suggested_value'] !== '') {
                    $recommended = self::validateFormSuggestedValue($field, (string)$it['suggested_value'], $candidates);
                }
                $item = self::item((string)($it['title'] ?? AdminAssistRules::FORM_FIELDS[$field]), (string)($it['detail'] ?? ''), (string)($it['suggestion'] ?? ''), $it['confidence'] ?? null, $apply !== '' ? $apply : null, $recommended);
                $item['field'] = $field;
                $items[] = $item;
                if ($recommended !== null && $apply !== '' && $mode === 'draft') {
                    $label = $field === 'cate_code' && isset($candidates[$recommended]) ? ('分类：' . $candidates[$recommended]) : AdminAssistRules::FORM_FIELDS[$field];
                    $draftFields[] = ['apply_path' => $apply, 'apply_to' => $apply, 'label' => $label, 'value' => $recommended];
                }
            }
        } else {
            // admin.notify
            $view = (string)($facts['view'] ?? 'notice');
            if ($view === 'notification') {
                foreach ((array)($data['items'] ?? []) as $it) {
                    if (!is_array($it)) continue;
                    $items[] = self::item((string)($it['title'] ?? '提示'), (string)($it['detail'] ?? ''), (string)($it['suggestion'] ?? ''), $it['confidence'] ?? null, null, null);
                }
                if ($mode === 'draft' && $draftRaw) {
                    $t = self::cleanDraftText($draftRaw['title'] ?? '', 100);
                    $c = self::cleanDraftText($draftRaw['content'] ?? '', 500);
                    if ($t !== '') $draftFields[] = ['apply_path' => null, 'apply_to' => null, 'label' => '公告标题（可复制到公告发布）', 'value' => $t];
                    if ($c !== '') $draftFields[] = ['apply_path' => null, 'apply_to' => null, 'label' => '公告正文（可复制到公告发布）', 'value' => $c];
                }
            } else {
                $paths = AdminAssistRules::NOTICE_APPLY_PATHS;
                foreach ((array)($data['items'] ?? []) as $it) {
                    if (!is_array($it)) continue;
                    $field = (string)($it['field'] ?? 'general');
                    $apply = $paths[$field] ?? '';
                    $recommended = null;
                    if ($mode !== 'explain' && in_array($field, ['title', 'content', 'link'], true) && array_key_exists('suggested_value', $it) && $it['suggested_value'] !== null && $it['suggested_value'] !== '') {
                        $recommended = self::validateNoticeSuggestedValue($field, (string)$it['suggested_value']);
                    }
                    $item = self::item((string)($it['title'] ?? '公告建议'), (string)($it['detail'] ?? ''), (string)($it['suggestion'] ?? ''), $it['confidence'] ?? null, $apply !== '' ? $apply : null, $recommended);
                    $item['field'] = $field;
                    $items[] = $item;
                    if ($recommended !== null && $apply !== '' && $mode === 'draft') {
                        $draftFields[] = ['apply_path' => $apply, 'apply_to' => $apply, 'label' => $apply === 'title' ? '公告标题' : ($apply === 'content' ? '公告正文' : '跳转链接'), 'value' => $recommended];
                    }
                }
                if ($mode === 'draft' && $draftRaw) {
                    $t = self::cleanDraftText($draftRaw['title'] ?? '', 100);
                    $c = self::cleanDraftText($draftRaw['content'] ?? '', 500);
                    $l = self::cleanNoticeLink((string)($draftRaw['link'] ?? ''));
                    $byPath = [];
                    foreach ($draftFields as $f) $byPath[$f['apply_path']] = $f;
                    if ($t !== '' && !isset($byPath['title'])) $draftFields[] = ['apply_path' => 'title', 'apply_to' => 'title', 'label' => '公告标题', 'value' => $t];
                    if ($c !== '' && !isset($byPath['content'])) $draftFields[] = ['apply_path' => 'content', 'apply_to' => 'content', 'label' => '公告正文', 'value' => $c];
                    if ($l !== '' && !isset($byPath['link'])) $draftFields[] = ['apply_path' => 'link', 'apply_to' => 'link', 'label' => '跳转链接', 'value' => $l];
                }
            }
        }

        // 确定性风险（必带）+ 模型风险（去重）
        $risks = [];
        $seen = [];
        $det = [];
        try {
            $det = AdminAssistRules::deterministicRisks($task, $facts);
        } catch (\Throwable $e) {
            $det = [];
        }
        foreach (array_merge($det, (array)($data['risks'] ?? [])) as $r) {
            if (!is_array($r)) continue;
            $title = self::clean($r['title'] ?? '', 24);
            $detail = self::clean($r['detail'] ?? '', 120);
            if ($title === '' && $detail === '') continue;
            if ($title === '') $title = mb_substr($detail, 0, 24);
            $key = $title . '|' . $detail;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $level = strtolower((string)($r['level'] ?? 'medium'));
            if (!in_array($level, ['high', 'medium', 'low'], true)) $level = 'medium';
            $risks[] = ['title' => $title, 'detail' => $detail, 'level' => $level];
            if (count($risks) >= self::MAX_RISKS + 2) break;
        }

        $summary = self::cleanSummary($data['summary'] ?? '');
        if ($summary === '') {
            $summary = $items ? (string)$items[0]['title'] : ($risks ? (string)$risks[0]['title'] : '已生成建议，请人工核对。');
        }

        $draft = null;
        if ($mode === 'draft' && $draftFields) {
            // 去重 + 限制
            $uniq = [];
            $seenPath = [];
            foreach ($draftFields as $f) {
                $k = (string)($f['apply_path'] ?? '') . '|' . (string)($f['label'] ?? '');
                if (isset($seenPath[$k])) continue;
                $seenPath[$k] = true;
                $uniq[] = $f;
                if (count($uniq) >= 12) break;
            }
            $draft = ['fields' => $uniq];
        }

        $warnings = [];
        foreach ($risks as $r) {
            $warnings[] = trim(($r['title'] !== '' ? $r['title'] : '提示') . ($r['detail'] !== '' ? '：' . $r['detail'] : ''));
        }

        $degraded = !empty($meta['degraded']);
        $reason = $degraded ? (string)($meta['degraded_reason'] ?? '') : '';

        return [
            'task' => $task,
            'page' => $page,
            'mode' => $mode,
            'summary' => $summary,
            'explain' => $summary,
            'items' => array_values($items),
            'risks' => array_values($risks),
            'warnings' => array_values($warnings),
            'draft' => $draft,
            'degraded' => $degraded,
            'cached' => !empty($meta['cached']),
            'degraded_reason' => $reason !== '' ? $reason : null,
            'trace_id' => (string)($meta['trace_id'] ?? ''),
            'disclaimer' => self::DISCLAIMER,
        ];
    }

    private static function item(string $title, string $detail, string $suggestion, $confidence, ?string $applyPath, ?string $recommended): array
    {
        $title = self::clean($title, 40);
        $detail = self::clean($detail, 240);
        $suggestion = self::clean($suggestion, 140);
        $conf = self::conf($confidence);
        return [
            'id' => '',
            'title' => $title !== '' ? $title : '提示',
            'detail' => $detail !== '' ? $detail : ($suggestion !== '' ? $suggestion : '请人工核对。'),
            'advice' => $detail !== '' ? $detail : ($suggestion !== '' ? $suggestion : '请人工核对。'),
            'suggestion' => $suggestion !== '' ? $suggestion : null,
            'recommended' => $recommended,
            'confidence' => $conf,
            'apply_path' => $applyPath,
            'apply_to' => $applyPath,
            'impact' => null,
            'risk' => null,
        ];
    }

    private static function validateFormSuggestedValue(string $field, string $value, array $candidates): ?string
    {
        $value = trim($value);
        if ($value === '') return null;
        if ($field === 'cate_code') {
            return isset($candidates[$value]) ? $value : null;
        }
        $limits = ['store_name' => 60, 'store_info' => 120, 'keyword' => 60, 'content_text' => 2000];
        if (!isset($limits[$field])) return null;
        if (mb_strlen($value) > $limits[$field]) return null;
        if (preg_match('/[\r\n]/u', $value) && $field !== 'content_text') return null;
        if (AiPiiGuard::scanPii($value)) return null;
        if (preg_match('#https?://|www\.#i', $value)) return null;
        $value = AiPiiGuard::redactText($value);
        return $value;
    }

    private static function cleanNoticeLink(string $link): string
    {
        $link = trim($link);
        if ($link === '') return '';
        if (strlen($link) > 255) return '';
        if (strpos($link, '/') !== 0 || preg_match('#^https?://|^//#i', $link) || preg_match('/\s/u', $link)) return '';
        if (AiPiiGuard::scanPii($link)) return '';
        return $link;
    }

    private static function validateNoticeSuggestedValue(string $field, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') return null;
        if ($field === 'title') {
            if (mb_strlen($value) > 100 || AiPiiGuard::scanPii($value)) return null;
            return AiPiiGuard::redactText($value);
        }
        if ($field === 'content') {
            if (mb_strlen($value) > 500 || AiPiiGuard::scanPii($value)) return null;
            return AiPiiGuard::redactText($value);
        }
        if ($field === 'link') return self::cleanNoticeLink($value);
        return null;
    }
}
