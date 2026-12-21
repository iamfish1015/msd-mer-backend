<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 话术推荐 · 任务处理器
// +----------------------------------------------------------------------
// | 只做三件事（由 AiGateway::withHandler 注入）：
// |   1) inputValidator 入参守卫：必须有 session_id + 非空 messages；
// |   2) promptBuilder  拼中文提示词：买家最近消息 + 知识库 + 历史相似回复 + 商品信息 + 物流/售后政策；
// |   3) validator       严格校验模型输出（3 条 / 每条 ≤80 字 / basis 白名单），并在**入缓存前**
// |                       完成红线标记与敏感词拦截 —— 缓存里的结果因此也是带标记、已过滤的。
// |
// | 铁律：
// |   · 只产草稿，**不发送**（本类不碰消息表；发送仍走 POST /v6/api/kefu/reply 由运营点确认）；
// |   · 不编事实：价格/规格/库存只能来自知识库或商品信息；资料没有就让 AI 写「我帮您确认」；
// |   · 每条都带 need_manual_confirm（价格/时效承诺）；含敏感词的整条丢弃，不展示；
// |   · 输出必须可解析 JSON，否则整次降级（前端不显示，不报错）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6KefuSuggestHandler
{
    const SUGGESTION_MAX = 3;
    const TEXT_MAX = 80;
    const READ_BUYER_MAX = 60;
    const BASIS_WHITELIST = ['kb', 'history', 'product', 'policy', 'ai'];

    // ================================================================ 入参守卫

    public function inputValidator(array $input, array $ctx): void
    {
        if (trim((string)($input['session_id'] ?? '')) === '') {
            throw new \InvalidArgumentException('缺少 session_id（会话标识）');
        }
        if (empty($input['messages']) || !is_array($input['messages'])) {
            throw new \InvalidArgumentException('会话消息为空，无法生成回复建议');
        }
    }

    // ================================================================ 提示词

    /**
     * @return array{system:string,user:string}
     */
    public function promptBuilder(array $input, array $ctx, array $def = []): array
    {
        $messages = [];
        foreach ((array)($input['messages'] ?? []) as $m) {
            if (!is_array($m)) continue;
            $role = (string)($m['role'] ?? '') === 'service' ? '客服' : '买家';
            $content = V6KefuAiPolicy::cut((string)($m['content'] ?? ''), 200);
            if ($content === '') continue;
            $messages[] = $role . '：' . $content;
        }

        $kb = [];
        foreach ((array)($input['kb'] ?? []) as $one) {
            if (!is_array($one)) continue;
            $kb[] = [
                '问' => (string)($one['question'] ?? ''),
                '答' => (string)($one['answer'] ?? ''),
                '分类' => (string)($one['category'] ?? ''),
            ];
        }

        $payload = [
            '会话标识' => (string)($input['session_id'] ?? ''),
            '买家最近消息（按时间正序）' => $messages,
            '平台知识库（第一优先事实来源）' => $kb,
            '历史相似会话里人工客服的回复（第二优先，仅参考措辞）' => array_values((array)($input['history_replies'] ?? [])),
            '商品信息（第三优先；没有就写"我帮您确认"）' => $input['product'] ?? null,
            '物流/售后政策（第四优先）' => array_values((array)($input['policy'] ?? [])),
        ];

        return [
            'system' => $this->systemPrompt(),
            'user' => '以下是本次会话的真实资料（业务中文 JSON）：'
                . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function systemPrompt(): string
    {
        return '你是每食达（冻品食材 B2B 平台）平台客服的「回复草稿助手」。'
            . '你的产出只给运营看，由运营挑选、修改后自己发送；你绝不直接联系买家。'
            . '资料优先级：①平台知识库 ②历史相似会话里人工客服的回复 ③商品信息 ④物流/售后政策；资料里没有的事实一律不要编。'
            . '只输出一个 JSON 对象，不要解释、不要 Markdown、不要代码围栏，结构固定为：'
            . '{"read_buyer":"一句话概括买家到底想要什么（不超过60字）","suggestions":['
            . '{"text":"给买家的回复草稿（不超过80字）","basis":"kb|history|product|policy|ai","confidence":0.0}]}。'
            . '硬性要求：'
            . '1) suggestions 必须正好 3 条，三条角度不同（例如：直接答复 / 补充说明或给依据 / 引导下一步或追问细节），不得互相复读。'
            . '2) 价格、优惠、赠品、运费、库存：只能照抄资料里的原值；资料没有就写「我帮您核实后回复」，禁止自己编数字。'
            . '3) 不承诺时效：不要写「明天到」「今天发」「保证」「一定」「当天」「48小时内」「最晚」这类话；买家问时效就答「我帮您确认发货安排」。'
            . '4) 不引导脱离平台：不写微信、电话、QQ、二维码、私下转账、红包；不承诺「加急」「包过」。'
            . '5) 不写广告法极限词（国家级/最高级/最佳/第一/百分之百）。'
            . '6) 语气：简短、商务、专业，像平台客服；不用「亲」「宝」，不用表情符号；一条话术只说一件事。'
            . '7) basis 只能从 kb/history/product/policy/ai 里选一个，表示这条草稿主要依据哪类资料；没有依据就写 ai。';
    }

    // ================================================================ 出参校验

    /**
     * @throws \RuntimeException
     */
    public function validator($decoded, array $input, array $ctx)
    {
        if (!is_array($decoded)) throw new \RuntimeException('模型输出不是对象');
        $list = $decoded['suggestions'] ?? null;
        if (!is_array($list) || !$list) throw new \RuntimeException('缺少 suggestions');

        $out = [];
        $seen = [];
        $dropped = 0;
        foreach ($list as $one) {
            if (!is_array($one)) continue;
            $text = V6KefuAiPolicy::plain((string)($one['text'] ?? ''));
            $text = V6KefuAiPolicy::cut($text, self::TEXT_MAX);
            if ($text === '') continue;
            // 敏感词：整条丢弃（拦截发生在入缓存前，缓存里不会留敏感话术）
            if (V6KefuAiPolicy::isSensitive($text)) {
                $dropped++;
                continue;
            }
            $key = preg_replace('/[\s，。！？、,.!?]+/u', '', $text);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;

            $basis = (string)($one['basis'] ?? 'ai');
            if (!in_array($basis, self::BASIS_WHITELIST, true)) $basis = 'ai';
            $confidence = (float)($one['confidence'] ?? 0.6);
            if ($confidence < 0) $confidence = 0.0;
            if ($confidence > 1) $confidence = 1.0;

            // 两条红线：价格 / 时效承诺 → 标「需人工确认」（不丢弃：运营可改后发）
            $red = V6KefuAiPolicy::redline($text);

            $out[] = [
                'text' => $text,
                'basis' => $basis,
                'basis_text' => V6KefuAiPolicy::basisText($basis),
                'confidence' => round($confidence, 2),
                'need_manual_confirm' => $red['hit'],
                'confirm_reasons' => $red['reasons'],
                'confirm_hint' => $red['hint'],
                'hit_words' => array_values(array_unique(array_merge($red['price_hits'], $red['delivery_hits']))),
            ];
            if (count($out) >= self::SUGGESTION_MAX) break;
        }

        if (!$out) {
            throw new \RuntimeException($dropped > 0 ? '生成结果全部命中敏感词，已拦截' : '没有可用的回复草稿');
        }

        $readBuyer = V6KefuAiPolicy::plain((string)($decoded['read_buyer'] ?? ''));
        return [
            'read_buyer' => V6KefuAiPolicy::cut($readBuyer, self::READ_BUYER_MAX),
            'suggestions' => $out,
            'dropped_sensitive' => $dropped,
        ];
    }
}
