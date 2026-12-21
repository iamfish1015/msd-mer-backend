<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· AiGateway 任务处理器
// | 任务：admin.review / admin.profit / admin.import / admin.diag / admin.help
// |
// | 职责：
// |   - inputValidator / promptBuilder / validator / degrade（给网关原生管线调用）；
// |   - compose()：把模型/降级 data 与确定性事实统一收口为接口响应；
// | 红线：
// |   - AI 只解释/建议/草稿；数字/建议档位/校验结果/CSV 全部来自确定性代码（模型不可改）；
// |   - prompt 只渲染中文业务事实，绝不输出内部键名/表名/uid/mer_id/手机号/证件/账户/凭证图 URL/业务单号明文；
// |   - 模型输出逐字段校验（长度/枚举/PII/链接/数字白名单），校验不过即降级为规则模板；
// |   - apply_path/回填值仅来自服务端白名单与页面既有字段；模型不能指定回填路径。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class AdminExtAssistHandler
{
    const DISCLAIMER = 'AI 建议，仅供参考 · 最终由人工确认 · 不自动提交/审核/执行';
    const MAX_SUMMARY = 160;
    const MAX_ITEMS = 8;
    const MAX_RISKS = 8;

    const TASKS = ['admin.review', 'admin.profit', 'admin.import', 'admin.diag', 'admin.help'];

    // ================================================================ 网关 handler 接口

    public function inputValidator(array $input, array $ctx): void
    {
        $task = (string)($input['task'] ?? '');
        if (!in_array($task, self::TASKS, true)) throw new \InvalidArgumentException('task 不合法');
        $mode = (string)($input['mode'] ?? '');
        if (!in_array($mode, ['explain', 'suggest', 'draft', 'check', 'sim'], true)) throw new \InvalidArgumentException('mode 不合法');
        if (!is_array($input['context'] ?? null)) throw new \InvalidArgumentException('context 格式错误');
        $page = (string)($input['page'] ?? '');
        if ($page === '' || strlen($page) > 64) throw new \InvalidArgumentException('page 不合法');
    }

    public function promptBuilder(array $safeInput, array $ctx, array $def): array
    {
        $task = (string)($safeInput['task'] ?? ($def['key'] ?? ''));
        $mode = (string)($safeInput['mode'] ?? 'suggest');
        $facts = is_array($safeInput['context'] ?? null) ? $safeInput['context'] : [];
        $question = AiPiiGuard::safeText((string)($safeInput['question'] ?? ''), 200);
        $modeTxt = self::modeLabel($mode);
        $jsonOnly = '只输出一个 JSON 对象，不要 markdown/代码块/多余文字；';

        if ($task === 'admin.review') {
            $sys = '你是每食达后台「审核助手」，服务售后审核/提现审核/买家认证审核/推广员审核，只做只读解释、风险提示与话术/模板建议，不自动审核、不自动通过/驳回、不改任何数据。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 只依据给定「业务摘要/确定性校验/风险/话术模板/建议档位」作答，不编造事实、金额、用户、订单或规则；不确定就写「请人工确认」；'
                . '2) 不得输出手机号、姓名、证件号、银行卡/账户、微信号、链接、单号明文；不得输出内部键名/表名/代码路径；'
                . '3) 建议档位（recommendation）由确定性规则给出，不得改写或另给相反结论；你只解释「为什么」并给操作提示；'
                . '4) ' . $jsonOnly . '结构：'
                . '{"summary":"≤100字一句话结论","items":[{"title":"≤24字","detail":"≤120字","suggestion":"≤80字","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}],"scripts":{"approve":"可选≤200字同意话术","reject":"可选≤200字驳回话术"},"draft":{}}；'
                . '5) items 最多 6 条：先讲清确定性校验中的未通过/提醒项，再给建议；不要重复粘贴整段规则；'
                . '6) scripts 只能基于给定模板改写，不得承诺收益/结果，不得编造政策；不能确认时省略；'
                . '7) 仅当模式为 draft 时输出 draft：key 只能取「可回填字段」中的字段，值为可直接回填的文本（≤字段上限、无敏感信息/链接）；draft 仅回填输入框，不代表已提交；explain/suggest 模式不要输出 draft；'
                . '8) 不得输出「已通过/已驳回/已退款」等已执行表述，只能写建议与人工操作提示。';
            $payload = [
                '场景' => (string)($facts['topic'] ?? ''),
                '模式' => $modeTxt,
                '业务摘要' => (array)($facts['subject'] ?? []),
                '确定性校验' => self::checksPayload((array)($facts['checks'] ?? [])),
                '确定性风险' => (array)($facts['risks'] ?? []),
                '建议档位（不可更改）' => (array)($facts['recommendation'] ?? []),
                '话术模板' => [
                    '同意' => (string)($facts['templates']['approve'] ?? ''),
                    '驳回' => (string)($facts['templates']['reject'] ?? ''),
                    '驳回模板' => array_map(function ($t) { return ['标签' => (string)($t['label'] ?? ''), '文本' => (string)($t['text'] ?? '')]; }, array_slice((array)($facts['templates']['reject_templates'] ?? []), 0, 6)),
                ],
                '可回填字段' => self::draftPathsPayload($facts),
                '操作人拟办' => ($facts['plan'] ?? '') === 'agree' ? '拟同意' : (($facts['plan'] ?? '') === 'reject' ? '拟驳回' : '未指定'),
                '用户问题' => $question,
            ];
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '审核事实与确定性校验（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }

        if ($task === 'admin.profit') {
            $sim = is_array($facts['sim'] ?? null) ? $facts['sim'] : null;
            $sys = '你是每食达后台「分润规则助手」，位于分润规则/规则集校验与试算场景，只做只读解释与建议，不修改规则、不保存、不发布、不通生成生效版本。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 校验结果与试算金额全部由确定性规则/分润引擎计算，你只能解释，不得自行重算、不得编造或修改任何数字、比例、金额、角色；'
                . '2) 只依据给定「确定性校验/试算结果/建议档位」作答；不确定就写「请人工确认」；'
                . '3) 不得承诺收益/保证效果；不得输出内部键名/表名、用户ID、商户ID、手机号、链接、人名/商家名；'
                . '4) ' . $jsonOnly . '结构：'
                . '{"summary":"≤100字一句话结论","items":[{"title":"≤24字","detail":"≤120字","suggestion":"≤80字","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}]}；'
                . '5) items 最多 6 条：优先解释未通过/提醒项（含差额/影响，若校验结果已给出），再给人工下一步建议；'
                . '6) 建议档位由确定性规则给出，不得改写；不要输出 draft，不要给新的比例/金额建议值（除确定性校验结果中已明确给出的差额/区间）；'
                . '7) 若试算存在未闭合、负毛利、警告或 V2 未启用，必须在 summary 或 risks 中明确提示口径与风险；'
                . '8) 试算结果仅供参考、不构成结算依据；实际以分润引擎/订单快照与人工发布为准。';
            $target = (array)($facts['target'] ?? []);
            if (($facts['domain'] ?? '') === 'rule_set' && isset($target['rules']) && is_array($target['rules']) && count($target['rules']) > 40) {
                $target['rules'] = array_slice($target['rules'], 0, 40);
                $target['rules_note'] = '规则较多，仅展示前 40 条（确定性校验已覆盖已提交规则）';
            }
            $payload = [
                '场景' => (string)($facts['topic'] ?? ''),
                '模式' => $modeTxt,
                '数据来源' => !empty($facts['draft']) ? '页面草稿（未保存）' : '已保存数据（只读）',
                '目标摘要' => $target,
                '确定性校验' => self::checksPayload((array)($facts['checks'] ?? [])),
                '确定性风险' => (array)($facts['risks'] ?? []),
                '建议档位（不可更改）' => (array)($facts['recommendation'] ?? []),
                '试算结果' => $sim,
                '试算说明' => (string)($facts['sim_note'] ?? ''),
                '用户问题' => $question,
            ];
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '分润校验与试算事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }

        if ($task === 'admin.import') {
            $sys = '你是每食达后台「商品批量导入纠错助手」，负责解释导入失败/警告行的中文原因、归纳高频问题并给出修正建议。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 只依据给定「逐行事实/表头与规则/确定性校验」解释，不编造商品、分类 code、价格、图片链接或政策；不确定就写「请人工确认」；'
                . '2) 不得输出图片 URL、链接、手机号、个人姓名、证件号、银行卡号；'
                . '3) 修正值与修正示例 CSV 由确定性程序生成（见逐行事实「已自动修正/需人工处理」），你只能解释与建议，不得另外编造修正值/价格；'
                . '4) ' . $jsonOnly . '结构：'
                . '{"summary":"≤100字一句话结论","items":[{"line":0,"title":"≤24字","detail":"≤120字","suggestion":"≤80字","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}]}；'
                . '5) items 最多 6 条：优先覆盖失败行最多的原因/共性（如必填缺失、分类不存在、储存方式枚举、价格/图片格式），并说明「修正示例仅供参考、需人工核对后重新预校验」；item 可带 line（对应行号，0=通用）；'
                . '6) 不得声称已导入/已修改商品；导入必须由人工确认执行；'
                . '7) 不输出 draft（修正示例由服务端生成）。';
            $payload = [
                '场景' => (string)($facts['topic'] ?? ''),
                '模式' => $modeTxt,
                '表头与校验规则' => (array)($facts['header'] ?? []),
                '统计' => (array)($facts['stats'] ?? []),
                '逐行事实' => (array)($facts['rows'] ?? []),
                '确定性校验' => self::checksPayload((array)($facts['checks'] ?? [])),
                '确定性风险' => (array)($facts['risks'] ?? []),
                '用户问题' => $question,
            ];
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '商品导入纠错事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }

        if ($task === 'admin.diag') {
            $sys = '你是每食达后台「异常诊断助手」，服务支付监控/支付对账/分润异常，只做只读诊断：给出可能原因、排查步骤与建议动作。'
                . '当前模式：' . $modeTxt . '。'
                . '硬性规则：1) 只依据给定「聚合摘要/发现/确定性排查步骤/建议」解释，不编造告警、订单、金额、差异、日志或政策；不确定就写「请人工确认」；'
                . '2) 不得输出手机号、姓名、证件、账户、链接、内部键名/表名/代码路径；单号仅可用给定脱敏形式；'
                . '3) 不得建议或声称自动补单、自动退款、自动改账、自动重跑对账、自动改状态；所有处理动作必须由人工确认并在对应页面/流程执行；'
                . '4) ' . $jsonOnly . '结构：'
                . '{"summary":"≤100字一句话结论","items":[{"title":"≤24字","detail":"≤120字","suggestion":"≤80字","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}],"steps":["可选：补充排查步骤，每条≤80字，最多4条"]}；'
                . '5) items 最多 6 条：先讲风险最高/最需先做的事项，再给下一步；不要重复粘贴全部发现；'
                . '6) steps 只补充确定性步骤未覆盖的排查点，不得写工具/接口/表名，不得含链接；'
                . '7) 只读诊断不构成资金操作依据；涉及资金/订单状态变更需人工复核与留痕。';
            $payload = [
                '场景' => (string)($facts['topic'] ?? ''),
                '模式' => $modeTxt,
                '摘要' => (array)($facts['subject'] ?? []),
                '确定性发现' => (array)($facts['findings'] ?? []),
                '确定性排查步骤' => (array)($facts['steps'] ?? []),
                '建议档位' => (array)($facts['recommendation'] ?? []),
                '用户问题' => $question,
            ];
            return [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => '支付/对账/分润诊断事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
            ];
        }

        // admin.help
        $cat = (array)($facts['catalog'] ?? []);
        $sys = '你是每食达后台「运营助手/页面帮助」，帮运营找功能、解释字段、说明操作步骤与常见问题。'
            . '当前模式：' . $modeTxt . '。'
            . '硬性规则：1) 只依据给定「页面帮助目录（步骤/去哪找/字段/FAQ/教程）」与全局常见问题回答，不编造菜单、按钮、页面、规则、政策、数值；不确定就写「请人工确认」或建议联系平台管理员；'
            . '2) 不得输出链接（教程链接由服务端静态给出）、手机号、微信号、证件号、内部键名/表名/代码路径；'
            . '3) 不得声称已替用户执行审核/提现/改价/补单/发通知；只给操作步骤与人工操作提示；'
            . '4) ' . $jsonOnly . '结构：'
            . '{"summary":"≤100字一句话结论","items":[{"title":"≤24字","detail":"≤120字","suggestion":"≤80字","confidence":0.8}],"risks":[{"title":"≤20字","detail":"≤80字","level":"high|medium|low"}],"faq":[{"q":"≤40字","a":"≤120字"}],"steps":["可选：≤80字"]}；'
            . '5) items 最多 5 条：先直接回答用户问题（若有），再补充关键步骤/注意事项；没有提问时概述本页最重要步骤；'
            . '6) faq 可选最多 2 条（只针对用户问题补充，不要照抄已有 FAQ）；steps 仅在目录无步骤或用户问题需要补充时给出（最多 4 条）；'
            . '7) 若用户提供了报错信息，先解释最可能原因与自查顺序；不输出技术内部细节。';
        $payload = [
            '页面' => (string)($facts['page_label'] ?? ''),
            '菜单位置' => (string)($facts['menu'] ?? ''),
            '页面概述' => (string)($cat['summary'] ?? ''),
            '操作步骤' => (array)($cat['steps'] ?? []),
            '去哪找' => (array)($cat['where'] ?? []),
            '字段解释' => (array)($cat['fields'] ?? []),
            '常见问题' => (array)($cat['faq'] ?? []),
            '全局常见问题' => (array)($facts['global_faq'] ?? []),
            '关联页面' => (array)($cat['related'] ?? []),
            '页面报错信息' => (string)($facts['error'] ?? ''),
            '用户问题' => $question,
        ];
        return [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => '后台页面帮助事实（JSON）：' . AiPiiGuard::canonicalJson($payload)],
        ];
    }

    public function validator(array $decoded, array $safeInput, array $ctx): array
    {
        $task = (string)($safeInput['task'] ?? '');
        $facts = is_array($safeInput['context'] ?? null) ? $safeInput['context'] : [];
        $mode = (string)($safeInput['mode'] ?? 'suggest');
        $data = [
            'summary' => self::clean((string)($decoded['summary'] ?? ''), self::MAX_SUMMARY),
            'items' => self::normItems($decoded['items'] ?? [], 6),
            'risks' => self::normRisks($decoded['risks'] ?? [], 5),
        ];
        if ($task === 'admin.review') {
            $draft = [];
            $paths = (array)($facts['draft_paths'] ?? []);
            $max = (int)($facts['draft_max'] ?? 200);
            if ($mode === 'draft' && is_array($decoded['draft'] ?? null)) {
                foreach ($paths as $p) {
                    if (!array_key_exists($p, $decoded['draft'])) continue;
                    $v = $decoded['draft'][$p];
                    if (!is_scalar($v)) continue;
                    $v = trim((string)$v);
                    if ($v === '') continue;
                    if ($p === 'customer_type') {
                        if (isset(AdminExtRules::CUSTOMER_TYPE_TEXT[$v])) $draft[$p] = $v;
                        continue;
                    }
                    if (mb_strlen($v) > $max) continue;
                    if (AiPiiGuard::scanPii($v)) continue;
                    if (preg_match('#https?://|www\.#i', $v)) continue;
                    $draft[$p] = AiPiiGuard::safeText($v, $max);
                }
            }
            $scripts = [];
            if (is_array($decoded['scripts'] ?? null)) {
                foreach (['approve', 'reject'] as $k) {
                    $v = $decoded['scripts'][$k] ?? '';
                    if (!is_scalar($v)) continue;
                    $v = trim((string)$v);
                    if ($v === '' || mb_strlen($v) > 200) continue;
                    if (AiPiiGuard::scanPii($v) || preg_match('#https?://|www\.#i', $v)) continue;
                    $scripts[$k] = AiPiiGuard::safeText($v, 200);
                }
            }
            $data['scripts'] = $scripts;
            $data['draft'] = $draft;
        } elseif ($task === 'admin.profit') {
            $data['draft'] = null;
        } elseif ($task === 'admin.import') {
            $data['lines'] = [];
            $data['draft'] = null;
        } elseif ($task === 'admin.diag') {
            $steps = [];
            if (is_array($decoded['steps'] ?? null)) {
                foreach ($decoded['steps'] as $s) {
                    if (!is_scalar($s)) continue;
                    $s = trim((string)$s);
                    if ($s === '' || mb_strlen($s) > 80) continue;
                    if (AiPiiGuard::scanPii($s) || preg_match('#https?://|www\.#i', $s)) continue;
                    $steps[] = AiPiiGuard::safeText($s, 80);
                    if (count($steps) >= 4) break;
                }
            }
            $data['steps'] = $steps;
        } else {
            $steps = [];
            if (is_array($decoded['steps'] ?? null)) {
                foreach ($decoded['steps'] as $s) {
                    if (!is_scalar($s)) continue;
                    $s = trim((string)$s);
                    if ($s === '' || mb_strlen($s) > 80) continue;
                    if (AiPiiGuard::scanPii($s) || preg_match('#https?://|www\.#i', $s)) continue;
                    $steps[] = AiPiiGuard::safeText($s, 80);
                    if (count($steps) >= 4) break;
                }
            }
            $faq = [];
            if (is_array($decoded['faq'] ?? null)) {
                foreach ($decoded['faq'] as $f) {
                    if (!is_array($f)) continue;
                    $q = trim((string)($f['q'] ?? ''));
                    $a = trim((string)($f['a'] ?? ''));
                    if ($q === '' || $a === '' || mb_strlen($q) > 40 || mb_strlen($a) > 120) continue;
                    if (AiPiiGuard::scanPii($q . $a) || preg_match('#https?://|www\.#i', $q . $a)) continue;
                    $faq[] = ['q' => AiPiiGuard::safeText($q, 40), 'a' => AiPiiGuard::safeText($a, 120)];
                    if (count($faq) >= 2) break;
                }
            }
            $data['steps'] = $steps;
            $data['faq'] = $faq;
        }

        // 数字白名单（不造数字）：review/profit/diag 三类涉及金额、比例、计数
        if (in_array($task, ['admin.review', 'admin.profit', 'admin.diag'], true)) {
            $text = (string)$data['summary'];
            foreach ([(array)$data['items'], (array)$data['risks']] as $list) {
                foreach ($list as $it) {
                    $text .= ' ' . (string)($it['title'] ?? '') . ' ' . (string)($it['detail'] ?? '') . ' ' . (string)($it['suggestion'] ?? '');
                }
            }
            if (isset($data['scripts']) && is_array($data['scripts'])) {
                foreach ($data['scripts'] as $s) $text .= ' ' . (string)$s;
            }
            if (isset($data['draft']) && is_array($data['draft'])) {
                foreach ($data['draft'] as $s) $text .= ' ' . (string)$s;
            }
            if (isset($data['steps']) && is_array($data['steps'])) {
                foreach ($data['steps'] as $s) $text .= ' ' . (string)$s;
            }
            if ($text !== '' && !AdminExtRules::numbersAllowed($text, $facts)) {
                throw new \RuntimeException('model_unverified_numbers');
            }
        }
        if ($data['summary'] === '' && !$data['items']) {
            throw new \RuntimeException('model_empty_output');
        }
        return $data;
    }

    public function degrade(array $safeInput, array $ctx, string $reason): array
    {
        $task = (string)($safeInput['task'] ?? '');
        $facts = is_array($safeInput['context'] ?? null) ? $safeInput['context'] : [];
        $mode = (string)($safeInput['mode'] ?? 'suggest');
        try {
            return AdminExtRules::fallbackFor($task, $facts, $mode);
        } catch (\Throwable $e) {
            return [
                'summary' => 'AI 暂不可用，已按规则提示人工核对（可稍后重试）。',
                'items' => [['title' => 'AI 暂不可用', 'detail' => '模型或规则服务暂不可用，未生成 AI 建议；请人工核对当前页面信息。', 'suggestion' => '请稍后重试或人工处理。', 'confidence' => null]],
                'risks' => [], 'draft' => null,
            ];
        }
    }

    // ================================================================ 统一收口 compose

    /**
     * @param string $task
     * @param array $facts 确定性事实
     * @param array $data 模型/降级数据
     * @param array $meta trace_id/degraded/cached/degraded_reason
     * @return array 接口 data
     */
    public static function compose(string $task, array $facts, array $data, array $meta = []): array
    {
        $mode = (string)($facts['mode'] ?? 'suggest');
        $page = (string)($facts['page'] ?? '');
        $domain = (string)($facts['domain'] ?? '');
        $items = [];
        foreach ((array)($data['items'] ?? []) as $it) {
            if (!is_array($it)) continue;
            $row = self::item((string)($it['title'] ?? ''), (string)($it['detail'] ?? ''), (string)($it['suggestion'] ?? ''), $it['confidence'] ?? null);
            foreach (['line', 'field'] as $k) {
                if (isset($it[$k]) && (is_int($it[$k]) || is_numeric($it[$k]))) {
                    $row[$k] = $k === 'line' ? max(0, (int)$it[$k]) : self::clean((string)$it[$k], 24);
                }
            }
            $items[] = $row;
        }
        $risks = [];
        $seen = [];
        $detRisks = [];
        foreach ((array)($facts['risks'] ?? []) as $r) {
            if (is_array($r)) $detRisks[] = $r;
        }
        foreach (array_merge($detRisks, (array)($data['risks'] ?? [])) as $r) {
            if (!is_array($r)) continue;
            $title = self::clean((string)($r['title'] ?? ''), 24);
            $detail = self::clean((string)($r['detail'] ?? ''), 120);
            if ($title === '' && $detail === '') continue;
            if ($title === '') $title = mb_substr($detail, 0, 24);
            $k = $title . '|' . $detail;
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $level = strtolower((string)($r['level'] ?? 'medium'));
            if (!in_array($level, ['high', 'medium', 'low'], true)) $level = 'medium';
            $risks[] = ['title' => $title, 'detail' => $detail, 'level' => $level];
            if (count($risks) >= self::MAX_RISKS) break;
        }
        $summary = self::clean((string)($data['summary'] ?? ''), self::MAX_SUMMARY);
        if ($summary === '') {
            $summary = $items ? (string)$items[0]['title'] : ($risks ? (string)$risks[0]['title'] : '已生成建议，请人工核对。');
        }
        $warnings = [];
        foreach ($risks as $r) $warnings[] = trim(($r['title'] !== '' ? $r['title'] : '提示') . ($r['detail'] !== '' ? '：' . $r['detail'] : ''));
        $degraded = !empty($meta['degraded']);
        $reason = $degraded ? (string)($meta['degraded_reason'] ?? '') : '';

        $out = [
            'task' => $task,
            'domain' => $domain,
            'page' => $page,
            'mode' => $mode,
            'summary' => $summary,
            'explain' => $summary,
            'items' => array_values($items),
            'risks' => array_values($risks),
            'warnings' => array_values($warnings),
            'draft' => null,
            'degraded' => $degraded,
            'cached' => !empty($meta['cached']),
            'degraded_reason' => $reason !== '' ? $reason : null,
            'trace_id' => (string)($meta['trace_id'] ?? ''),
            'disclaimer' => self::DISCLAIMER,
        ];
        if ($degraded) {
            $out['notice'] = self::degradeNotice($reason);
        }

        if ($task === 'admin.review') {
            $out['topic'] = (string)($facts['topic'] ?? '');
            $out['scene'] = (string)($facts['scene'] ?? '');
            $out['basis'] = self::checksOut((array)($facts['checks'] ?? []));
            $out['recommendation'] = (array)($facts['recommendation'] ?? []);
            $tpl = (array)($facts['templates'] ?? []);
            $aiScripts = is_array($data['scripts'] ?? null) ? $data['scripts'] : [];
            $out['scripts'] = [
                'approve' => isset($aiScripts['approve']) && $aiScripts['approve'] !== '' ? (string)$aiScripts['approve'] : (string)($tpl['approve'] ?? ''),
                'reject' => isset($aiScripts['reject']) && $aiScripts['reject'] !== '' ? (string)$aiScripts['reject'] : (string)($tpl['reject'] ?? ''),
                'approve_source' => isset($aiScripts['approve']) && $aiScripts['approve'] !== '' ? 'ai' : 'template',
                'reject_source' => isset($aiScripts['reject']) && $aiScripts['reject'] !== '' ? 'ai' : 'template',
                'reject_templates' => array_values((array)($tpl['reject_templates'] ?? [])),
                'reply_max' => (int)($facts['draft_max'] ?? 200),
            ];
            $out['facts_summary'] = (array)($facts['subject'] ?? []);
            $out['apply_path'] = (string)($facts['apply_path'] ?? '');
            if ($mode === 'draft') {
                $out['draft'] = ['fields' => self::reviewDraftFields($facts, $data)];
            }
        } elseif ($task === 'admin.profit') {
            $out['topic'] = (string)($facts['topic'] ?? '');
            $out['checks'] = self::checksOut((array)($facts['checks'] ?? []));
            $out['recommendation'] = (array)($facts['recommendation'] ?? []);
            $out['sim'] = $facts['sim'] ?? null;
            $out['sim_note'] = (string)($facts['sim_note'] ?? '');
            $out['facts_summary'] = (array)($facts['target'] ?? []);
            $out['source'] = (string)($facts['source'] ?? '');
        } elseif ($task === 'admin.import') {
            $out['topic'] = (string)($facts['topic'] ?? '');
            $out['checks'] = self::checksOut((array)($facts['checks'] ?? []));
            $out['recommendation'] = (array)($facts['recommendation'] ?? []);
            $out['stats'] = (array)($facts['stats'] ?? []);
            $out['header'] = (array)($facts['header'] ?? []);
            $out['facts_summary'] = ['stats' => (array)($facts['stats'] ?? []), 'rows' => (array)($facts['rows'] ?? [])];
            $out['draft'] = $facts['draft'] ?? null;
            $out['rows'] = (array)($facts['draft']['rows'] ?? []);
        } elseif ($task === 'admin.diag') {
            $out['topic'] = (string)($facts['topic'] ?? '');
            $out['findings'] = array_values((array)($facts['findings'] ?? []));
            $out['recommendation'] = (array)($facts['recommendation'] ?? []);
            $out['facts_summary'] = (array)($facts['subject'] ?? []);
            $detSteps = array_values((array)($facts['steps'] ?? []));
            $aiSteps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
            $out['steps'] = self::mergeSteps($detSteps, $aiSteps);
        } else {
            // admin.help
            $cat = (array)($facts['catalog'] ?? []);
            $out['topic'] = (string)($facts['topic'] ?? '');
            $out['page_label'] = (string)($facts['page_label'] ?? '');
            $out['menu'] = (string)($facts['menu'] ?? '');
            $detSteps = array_values((array)($cat['steps'] ?? []));
            $aiSteps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
            $out['steps'] = $detSteps ? array_slice($detSteps, 0, 8) : self::mergeSteps([], $aiSteps);
            $out['where'] = array_values((array)($cat['where'] ?? []));
            $out['fields'] = array_values((array)($cat['fields'] ?? []));
            $faq = array_values((array)($cat['faq'] ?? []));
            foreach ((array)($data['faq'] ?? []) as $f) {
                if (!is_array($f) || !isset($f['q'], $f['a'])) continue;
                $dup = false;
                foreach ($faq as $ex) if ((string)$ex['q'] === (string)$f['q']) $dup = true;
                if (!$dup && count($faq) < 8) $faq[] = ['q' => (string)$f['q'], 'a' => (string)$f['a']];
            }
            $out['faq'] = $faq;
            $out['tutorial'] = (array)($cat['tutorial'] ?? []);
            $out['related'] = array_values((array)($cat['related'] ?? []));
            $out['suggested_questions'] = array_values((array)($facts['suggested_questions'] ?? []));
            $out['ai_entry'] = (array)($facts['ai_entry'] ?? ['kind' => 'help']);
            $out['facts_summary'] = ['page_label' => (string)($facts['page_label'] ?? ''), 'menu' => (string)($facts['menu'] ?? '')];
        }
        return $out;
    }

    // ================================================================ 回填字段

    private static function reviewDraftFields(array $facts, array $data): array
    {
        $fields = [];
        $allowed = (array)($facts['draft_paths'] ?? []);
        $max = (int)($facts['draft_max'] ?? 200);
        $labels = [
            'reply' => '审核回复 / 驳回原因',
            'remark' => '审核备注 / 驳回原因',
            'reason' => '审核原因 / 驳回原因',
            'fail_msg' => '驳回原因',
            'customer_type' => '建议客户类型',
        ];
        $aiDraft = is_array($data['draft'] ?? null) ? $data['draft'] : [];
        $default = (string)($facts['default_draft'] ?? '');
        foreach ($allowed as $path) {
            $path = (string)$path;
            if ($path === 'customer_type') {
                $val = '';
                if (isset($aiDraft['customer_type']) && isset(AdminExtRules::CUSTOMER_TYPE_TEXT[$aiDraft['customer_type']])) {
                    $val = (string)$aiDraft['customer_type'];
                } elseif (!empty($facts['default_customer_type'])) {
                    $val = (string)$facts['default_customer_type'];
                }
                if ($val === '') continue;
                $fields[] = [
                    'apply_path' => 'customer_type', 'apply_to' => 'customer_type',
                    'label' => $labels['customer_type'] . '（' . AdminExtRules::CUSTOMER_TYPE_TEXT[$val] . '）',
                    'value' => $val, 'value_label' => AdminExtRules::CUSTOMER_TYPE_TEXT[$val], 'max_len' => 16,
                ];
                continue;
            }
            $val = '';
            if (isset($aiDraft[$path]) && is_scalar($aiDraft[$path]) && trim((string)$aiDraft[$path]) !== '') {
                $val = trim((string)$aiDraft[$path]);
            } elseif ($default !== '') {
                $val = $default;
            }
            if ($val === '') continue;
            if (mb_strlen($val) > $max) $val = mb_substr($val, 0, $max);
            $fields[] = [
                'apply_path' => $path, 'apply_to' => $path,
                'label' => $labels[$path] ?? $path,
                'value' => $val, 'max_len' => $max,
            ];
        }
        return $fields;
    }

    private static function mergeSteps(array $det, array $ai): array
    {
        $out = [];
        $seen = [];
        foreach (array_merge($det, $ai) as $s) {
            $s = self::clean((string)$s, 160);
            if ($s === '' || isset($seen[$s])) continue;
            $seen[$s] = true;
            $out[] = $s;
            if (count($out) >= 10) break;
        }
        return $out;
    }

    // ================================================================ 清洗工具

    private static function item(string $title, string $detail, string $suggestion, $confidence): array
    {
        $title = self::clean($title, 40);
        $detail = self::clean($detail, 240);
        $suggestion = self::clean($suggestion, 140);
        $conf = is_numeric($confidence) ? max(0.0, min(1.0, (float)$confidence)) : null;
        if ($detail === '') $detail = $suggestion !== '' ? $suggestion : '请人工核对。';
        return [
            'id' => '',
            'title' => $title !== '' ? $title : '提示',
            'detail' => $detail,
            'advice' => $detail,
            'suggestion' => $suggestion !== '' ? $suggestion : null,
            'recommended' => null,
            'confidence' => $conf,
            'apply_path' => null,
            'apply_to' => null,
            'impact' => null,
            'risk' => null,
        ];
    }

    private static function clean(string $v, int $max): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
        $s = preg_replace('/\s+/u', ' ', (string)$s);
        $s = trim((string)$s);
        if (AiPiiGuard::scanPii($s)) $s = AiPiiGuard::redactText($s);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }

    private static function normItems($raw, int $max): array
    {
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $it) {
            if (!is_array($it)) continue;
            $row = [
                'title' => self::clean((string)($it['title'] ?? ''), 24),
                'detail' => self::clean((string)($it['detail'] ?? ''), 120),
                'suggestion' => self::clean((string)($it['suggestion'] ?? ''), 80),
                'confidence' => is_numeric($it['confidence'] ?? null) ? max(0.0, min(1.0, (float)$it['confidence'])) : null,
            ];
            if (isset($it['line']) && is_numeric($it['line'])) $row['line'] = max(0, (int)$it['line']);
            if (isset($it['field']) && is_scalar($it['field'])) $row['field'] = self::clean((string)$it['field'], 24);
            if ($row['title'] === '' && $row['detail'] === '') continue;
            $out[] = $row;
            if (count($out) >= $max) break;
        }
        return $out;
    }

    private static function normRisks($raw, int $max): array
    {
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $r) {
            if (!is_array($r)) continue;
            $title = self::clean((string)($r['title'] ?? ''), 24);
            $detail = self::clean((string)($r['detail'] ?? ''), 80);
            if ($title === '' && $detail === '') continue;
            $level = strtolower((string)($r['level'] ?? 'medium'));
            if (!in_array($level, ['high', 'medium', 'low'], true)) $level = 'medium';
            $out[] = ['title' => $title !== '' ? $title : mb_substr($detail, 0, 24), 'detail' => $detail, 'level' => $level];
            if (count($out) >= $max) break;
        }
        return $out;
    }

    private static function checksPayload(array $checks): array
    {
        $map = ['pass' => '通过', 'warn' => '提醒', 'fail' => '未通过', 'info' => '说明'];
        $out = [];
        foreach ($checks as $c) {
            if (!is_array($c)) continue;
            $out[] = [
                '项目' => (string)($c['label'] ?? ''),
                '结果' => $map[(string)($c['status'] ?? 'info')] ?? '说明',
                '说明' => (string)($c['message'] ?? ''),
            ];
            if (count($out) >= 24) break;
        }
        return $out;
    }

    private static function checksOut(array $checks): array
    {
        $out = [];
        foreach ($checks as $c) {
            if (!is_array($c)) continue;
            $out[] = [
                'code' => (string)($c['code'] ?? ''),
                'label' => (string)($c['label'] ?? ''),
                'status' => (string)($c['status'] ?? 'info'),
                'message' => (string)($c['message'] ?? ''),
            ];
        }
        return $out;
    }

    private static function draftPathsPayload(array $facts): array
    {
        $labels = [
            'reply' => '审核回复/驳回原因', 'remark' => '审核备注/驳回原因', 'reason' => '审核原因/驳回原因',
            'fail_msg' => '驳回原因', 'customer_type' => '客户类型（仅限 restaurant/chain/canteen/wholesale 对应中文：餐饮门店/餐饮连锁/食堂集采/二批渠道；回填值用英文键）',
        ];
        $out = [];
        foreach ((array)($facts['draft_paths'] ?? []) as $p) {
            $p = (string)$p;
            $out[] = ['字段' => $p, '含义' => $labels[$p] ?? $p, '最大长度' => $p === 'customer_type' ? 16 : (int)($facts['draft_max'] ?? 200)];
        }
        return $out;
    }

    private static function modeLabel(string $mode): string
    {
        $map = [
            'explain' => 'explain（只读解释，不给可回填草稿）',
            'suggest' => 'suggest（建议，可给话术/解释）',
            'draft' => 'draft（建议 + 可回填草稿）',
            'check' => 'check（确定性校验 + 解释）',
            'sim' => 'sim（确定性试算 + 解释）',
        ];
        return $map[$mode] ?? $mode;
    }

    private static function degradeNotice(string $reason): string
    {
        $map = [
            'budget_exceeded' => '今日 AI 预算已达上限，已展示规则提示；请明日再试或人工处理。',
            'quota_exceeded' => '今日该场景 AI 配额已用完，已展示规则提示；请明日再试或人工处理。',
            'rate_limited' => '操作过于频繁，已限流并展示规则提示；请稍后再试或人工处理。',
            'global_cap_exceeded' => '今日 AI 调用量已达上限，已展示规则提示；请明日再试或人工处理。',
            'model_timeout' => 'AI 响应超时，已展示规则提示；请稍后重试或人工处理。',
            'no_key' => 'AI 模型未配置，已展示规则提示；请联系平台管理员或人工处理。',
            'bad_json' => 'AI 返回格式异常，已展示规则提示；请稍后重试或人工处理。',
            'invalid_output' => 'AI 输出未通过校验（可能包含未经校验的数字或不确定内容），已改为规则提示；请以确定性校验/试算结果为准。',
            'model_unverified_numbers' => 'AI 输出包含未经校验的数字，已改为规则提示；请以确定性校验/试算结果为准。',
            'pii_guard' => '内容命中敏感信息保护，已阻止调用模型并展示规则提示。',
        ];
        if (isset($map[$reason])) return $map[$reason];
        return 'AI 暂不可用，已展示规则提示；请人工核对或稍后重试。';
    }
}
