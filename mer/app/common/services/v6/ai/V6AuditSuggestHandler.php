<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · AI 审核建议 · 任务处理器（prompt_builder + validator + input_validator）
// +----------------------------------------------------------------------
// | 由 AiGateway::withHandler() 按 handler_class 注入；只做三件事：
// |   1) inputValidator  入参守卫（必须有 product_id，facts 必须是白名单数组）
// |   2) promptBuilder   把「商品真实字段 + 规则体检」拼成中文提示词（不含商户名/联系人/手机号/成本金额）
// |   3) validator       严格校验模型输出（verdict 枚举 / confidence 0-1 / summary ≤120 字 / 话术润色可选）
// |
// | 铁律（任务书 2026-12-18）：
// |   · AI 只建议不决策：本类不写任何审核状态、不触发任何写接口；
// |   · 不编造商品事实：提示词里的事实全部来自 V6ProductService::auditDetail + 合规字段；
// |   · 话术只能来自已审模板库 AiAssistTemplates（T10/T11/T12），模型只允许"润色措辞"，
// |     润色稿必须过模板库同款禁用词扫描，否则回落模板原文；
// |   · 不输出法规编号/标准号/评分/内部字段名（AiJargonSanitizer::promptRule 由网关统一追加）。
// |
// | 与老 /admin 助手的关系：system prompt 的硬性口径（必填 5 项 + 进口条件项 + 选填 5 项、
// | 图片只论数量、不引用法规、不推断配料、信息不足写"请人工核对"）直接沿用
// | ProductAiReviewService::buildSystemPrompt()，本次只是把输出结构从 risks/suggestions
// | 扩成 verdict/confidence/summary/risks/scripts。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6AuditSuggestHandler
{
    /** 结论倾向枚举（前端三种颜色） */
    const VERDICTS = ['pass_likely', 'need_fix', 'reject_suggest'];

    const VERDICT_TEXT = [
        'pass_likely' => '建议通过',
        'need_fix' => '需补件',
        'reject_suggest' => '建议驳回',
    ];

    const SUMMARY_MAX = 120;
    const RISK_NOTE_MAX = 60;
    const RISK_NOTES_MAX = 5;

    /** 模板 id → 约定用途（话术润色稿必须带上原模板 id） */
    const SCRIPT_TEMPLATES = ['T10', 'T11', 'T12'];

    // ================================================================ 入参守卫

    /**
     * @throws \InvalidArgumentException
     */
    public function inputValidator(array $input, array $ctx): void
    {
        if ((int)($input['product_id'] ?? 0) <= 0) {
            throw new \InvalidArgumentException('缺少 product_id');
        }
        if (empty($input['facts']) || !is_array($input['facts'])) {
            throw new \InvalidArgumentException('商品事实为空，无法生成建议');
        }
        if (!isset($input['rule']) || !is_array($input['rule'])) {
            throw new \InvalidArgumentException('规则体检结果缺失');
        }
    }

    // ================================================================ 提示词

    /**
     * @return array{system:string,user:string}
     */
    public function promptBuilder(array $input, array $ctx, array $def = []): array
    {
        $facts = (array)($input['facts'] ?? []);
        $rule = (array)($input['rule'] ?? []);
        $scripts = (array)($input['scripts'] ?? []);

        $payload = [
            '商品事实（业务中文）' => $facts,
            '规则体检结论' => (string)($rule['summary'] ?? ''),
            '缺项（规则，来自商品真实字段）' => $this->titles($rule['missing'] ?? []),
            '风险标签（规则）' => $this->titles($rule['risks'] ?? []),
            '待润色话术（已审模板，只允许润色措辞，不得改事实/加要求）' => $this->scriptPairs($scripts),
        ];

        return [
            'system' => $this->systemPrompt(),
            'user' => '商品数据、规则体检与待润色话术（业务中文）：'
                . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function titles($list): array
    {
        $out = [];
        foreach ((array)$list as $it) {
            $t = is_array($it) ? (string)($it['label'] ?? ($it['title'] ?? ($it['text'] ?? ''))) : (string)$it;
            $t = trim($t);
            if ($t !== '') $out[] = $t;
        }
        return array_values(array_unique($out));
    }

    private function scriptPairs($scripts): array
    {
        $out = [];
        foreach ((array)$scripts as $s) {
            if (!is_array($s)) continue;
            $id = (string)($s['template_id'] ?? '');
            $text = trim((string)($s['text'] ?? ''));
            if ($id === '' || $text === '') continue;
            $out[$id] = $text;
        }
        return $out;
    }

    /** 与老 /admin AI 审核助手同源的口径，只把输出结构改成"结论倾向 + 摘要 + 话术润色" */
    private function systemPrompt(): string
    {
        return '你是每食达（冻品供应链）平台商品审核的"第二双眼睛 + 话术助手"。'
            . '规则体检由平台规则引擎给出，是事实与缺项的唯一来源；你只给出「结论倾向 + 一句话摘要 + 风险口语解释 + 话术润色」，不替审核员做决定。'
            . '只输出一个 JSON 对象，不要输出解释、Markdown 或代码围栏，结构固定为：'
            . '{"verdict":"pass_likely|need_fix|reject_suggest","confidence":0.0,"summary":"不超过120字的中文摘要",'
            . '"risk_notes":["风险口语解释1"],"script_polish":{"T10":"润色后的话术","T11":"润色后的话术","T12":"润色后的话术"}}。'
            . '硬性要求：'
            . '1) verdict 只能三选一：pass_likely（资料齐全、可建议通过）/ need_fix（缺必填项、可建议补件）/ reject_suggest（存在不可整改或明显不合规、可建议驳回）。'
            . '规则体检里出现任何缺项时，verdict 不得写 pass_likely。'
            . '2) confidence 为 0 到 1 之间的小数（保留两位），表示你对该倾向的把握；信息不足时给低分并写"请人工核对"。'
            . '3) summary 不超过 120 字，一段话讲清「能不能过 + 最关键的一两个原因」，不写序号、不写英文、不写字段名。'
            . '4) risk_notes 最多 5 条，每条不超过 60 字，只解释「看哪里、为什么需要核对」，不要重复规则缺项原文，没有内容就返回空数组。'
            . '5) script_polish 只能对给定模板话术做措辞润色（更客气、更清楚、更短），必须保留原意与全部要求，'
            . '不得新增任何事实、金额、数量、期限、法规编号、标准号、企业名或承诺（如"保证通过/一定过/当天处理"），不得删除模板里的整改要求；'
            . '润色后长度不得超过原文的 1.2 倍。模板话术未给出时对应键可省略。'
            . '6) 只依据「商品事实 + 规则体检」作答，不得编造未提供的信息；信息不足或无法确认时写"请人工核对"。'
            . '7) 必填口径：净含量、保质期、贮存条件、产地、生产商为必填；进口单证仅进口商品条件必填；'
            . '每件内装数（箱规）、生产许可证号（SC）、执行标准、包装图、商品条码为选填，选填缺失只能写"建议补充（选填，不阻断通过）"，'
            . '严禁写成"必需/必须/缺少/未填/风险"，不得把选填项列为风险或缺项。'
            . '8) 图片只看数量（主图 1 张为必填，规则体检已判定），不得判断清晰度、真实性、是否盗图；未读证照原件与包装标签实拍，不得声称已核对。'
            . '9) 不得引用任何法律法规、国家标准或条款编号，不得写"违反国家标准/法规"。'
            . '10) 标题/口味（奥尔良、日式、香辣、原味等）只是口味描述，不得据此认定虚假宣传；'
            . '只有出现"最、第一、100%、无添加、零添加、治疗、根治、国家级"等绝对化或医疗用语时，才可提示"请人工核对宣传用语是否合规"。'
            . '11) 严禁输出 score、conclusion、通过/驳回的最终决定、评分、结论 等字样；严禁出现英文变量名、字段名、下划线代码词、表名、配置键、文件路径、SQL。'
            . '12) 涉及净含量、箱规、克重/包数等换算时，不要自行推算或断言"不一致"，只写"请人工核对数量是否一致"。'
            . '13) 成本口径以规则体检为准：未列"缺成本"时严禁写"缺成本/成本待补录"；面对商户的话术不得出现 AI、模型、算法、置信度、字段名。';
    }

    // ================================================================ 出参校验

    /**
     * 严格校验模型输出；不合法直接抛异常 → 网关按 invalid_output 降级（不伪造结论）。
     *
     * @param mixed $decoded 模型 JSON 解析结果
     * @param array $safeInput 网关脱敏后的入参
     * @param array $ctx
     * @return array{verdict:string,confidence:float,summary:string,risk_notes:array,script_polish:array,verdict_adjusted:bool,verdict_raw:string}
     * @throws \InvalidArgumentException
     */
    public function validator($decoded, array $safeInput, array $ctx): array
    {
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('模型输出不是对象');
        }

        $rawVerdict = trim((string)($decoded['verdict'] ?? ''));
        $verdict = self::normalizeVerdict($rawVerdict);
        if ($verdict === '') {
            throw new \InvalidArgumentException('verdict 不在约定枚举内');
        }

        $confidence = $decoded['confidence'] ?? null;
        if (!is_numeric($confidence)) {
            throw new \InvalidArgumentException('confidence 缺失或非数字');
        }
        $confidence = (float)$confidence;
        if ($confidence > 1 && $confidence <= 100) $confidence = $confidence / 100;
        $confidence = max(0.0, min(1.0, round($confidence, 2)));

        $summary = $this->cleanInline((string)($decoded['summary'] ?? ''));
        if ($summary === '') {
            throw new \InvalidArgumentException('summary 为空');
        }
        $summary = self::cut($summary, self::SUMMARY_MAX);

        // 规则一致性闸门：有缺项时不允许"建议通过"（只纠正倾向，不改事实，不写业务）
        $verdictAdjusted = false;
        $missingCount = count((array)($safeInput['rule']['missing'] ?? []));
        if ($missingCount > 0 && $verdict === 'pass_likely') {
            $verdict = 'need_fix';
            $verdictAdjusted = true;
        }

        $riskNotes = [];
        $rawNotes = $decoded['risk_notes'] ?? [];
        if (is_array($rawNotes)) {
            foreach ($rawNotes as $n) {
                $t = $this->cleanInline(is_array($n) ? (string)($n['text'] ?? '') : (string)$n);
                if ($t === '' || in_array($t, $riskNotes, true)) continue;
                $riskNotes[] = self::cut($t, self::RISK_NOTE_MAX);
                if (count($riskNotes) >= self::RISK_NOTES_MAX) break;
            }
        }

        $polish = [];
        $rawPolish = $decoded['script_polish'] ?? [];
        if (is_array($rawPolish)) {
            foreach ($rawPolish as $k => $v) {
                $id = is_string($k) ? strtoupper(trim($k)) : '';
                if (!in_array($id, self::SCRIPT_TEMPLATES, true)) continue;
                $t = $this->cleanInline(is_array($v) ? (string)($v['text'] ?? '') : (string)$v);
                if ($t === '') continue;
                $polish[$id] = self::cut($t, 500);
            }
        }

        return [
            'verdict' => $verdict,
            'confidence' => $confidence,
            'summary' => $summary,
            'risk_notes' => $riskNotes,
            'script_polish' => $polish,
            'verdict_adjusted' => $verdictAdjusted,
            'verdict_raw' => $rawVerdict,
        ];
    }

    /** 模型可能回中文/大写/空格变体，统一映射；无法识别返回 '' */
    public static function normalizeVerdict(string $raw): string
    {
        $v = strtolower(trim($raw));
        $v = str_replace(['-', ' '], '_', $v);
        $map = [
            'pass_likely' => 'pass_likely', 'pass' => 'pass_likely', 'approve' => 'pass_likely', 'suggest_pass' => 'pass_likely',
            '建议通过' => 'pass_likely', '可通过' => 'pass_likely', '通过' => 'pass_likely',
            'need_fix' => 'need_fix', 'needfix' => 'need_fix', 'fix' => 'need_fix', 'supplement' => 'need_fix',
            '需补件' => 'need_fix', '补件' => 'need_fix', '需补充' => 'need_fix', '需整改' => 'need_fix',
            'reject_suggest' => 'reject_suggest', 'reject' => 'reject_suggest', 'suggest_reject' => 'reject_suggest',
            '建议驳回' => 'reject_suggest', '驳回' => 'reject_suggest', '不通过' => 'reject_suggest',
        ];
        return $map[$v] ?? '';
    }

    /** 单行化：去换行/制表、压空白、去首尾标点空白 */
    private function cleanInline(string $text): string
    {
        $t = str_replace(["\r", "\n", "\t"], ' ', $text);
        $t = (string)preg_replace('/\s+/u', ' ', $t);
        $t = (string)preg_replace('/^[\s\-—·*•0-9\.、）)（(]+/u', '', $t);
        return trim($t);
    }

    public static function cut(string $text, int $max): string
    {
        if ($max <= 0) return $text;
        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $max) {
            return mb_substr($text, 0, $max, 'UTF-8');
        }
        return $text;
    }
}
