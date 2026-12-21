<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 智能摘要 · 任务处理器
// +----------------------------------------------------------------------
// | 只做三件事（由 AiGateway::withHandler 注入）：
// |   1) inputValidator 入参守卫：session_id + 至少 min_messages 条消息（阈值由 Service 控制）；
// |   2) promptBuilder  只喂「买家说了什么 + 客服回了什么」，不含知识库/商品等大段资料（省钱）；
// |   3) validator       校验结构（intent ≤40 字 / key_points ≤3 条 / 情绪与紧急度枚举），
// |                       并给出 needs_manual_confirm（摘要里提到价格/时效也让运营留意）。
// |
// | 输出用途：聊天窗顶部一行灰底「买家询问：XX 商品什么时候到货，要求加急」。
// | 铁律：只复述买家诉求，不编造、不下判断、不写内部字段名；输出异常整次降级（前端不显示）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6KefuSummaryHandler
{
    const INTENT_MAX = 40;
    const POINT_MAX = 30;
    const POINTS_MAX = 3;

    const EMOTIONS = ['neutral', 'anxious', 'angry'];
    const EMOTION_TEXT = ['neutral' => '平稳', 'anxious' => '着急', 'angry' => '不满'];
    const URGENCY = ['normal', 'urgent'];
    const URGENCY_TEXT = ['normal' => '常规', 'urgent' => '加急'];

    // ================================================================ 入参守卫

    public function inputValidator(array $input, array $ctx): void
    {
        if (trim((string)($input['session_id'] ?? '')) === '') {
            throw new \InvalidArgumentException('缺少 session_id（会话标识）');
        }
        if (empty($input['messages']) || !is_array($input['messages'])) {
            throw new \InvalidArgumentException('会话消息为空，无法生成摘要');
        }
    }

    // ================================================================ 提示词

    /**
     * @return array{system:string,user:string}
     */
    public function promptBuilder(array $input, array $ctx, array $def = []): array
    {
        $lines = [];
        foreach ((array)($input['messages'] ?? []) as $m) {
            if (!is_array($m)) continue;
            $role = (string)($m['role'] ?? '') === 'service' ? '客服' : '买家';
            $content = V6KefuAiPolicy::cut((string)($m['content'] ?? ''), 200);
            if ($content === '') continue;
            $lines[] = $role . '：' . $content;
        }
        $payload = [
            '会话标识' => (string)($input['session_id'] ?? ''),
            '对话记录（按时间正序）' => $lines,
            '买家历史订单摘要（可选，没有就不提）' => $input['order_hint'] ?? null,
        ];
        return [
            'system' => $this->systemPrompt(),
            'user' => '以下是这位买家与客服的对话记录（业务中文 JSON）：'
                . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function systemPrompt(): string
    {
        return '你是每食达（冻品食材 B2B 平台）客服工作台的「会话摘要助手」。'
            . '运营扫一眼摘要就知道这位买家想要什么、急不急，从而决定先回哪一条。'
            . '只输出一个 JSON 对象，不要解释、不要 Markdown、不要代码围栏，结构固定为：'
            . '{"intent":"一句话概括买家想要什么（以「买家询问：」或「买家要求：」开头，不超过40字）",'
            . '"key_points":["关键诉求要点1","要点2"],'
            . '"buyer_emotion":"neutral|anxious|angry","urgency":"normal|urgent","needs_manual_confirm":false}。'
            . '硬性要求：'
            . '1) 只根据对话记录复述买家诉求，不推测身份、不编造商品/订单/金额信息。'
            . '2) intent 必须是一个完整短句，包含买家在问什么；例如「买家询问：白条鸭什么时候到货，要求加急」。'
            . '3) key_points 最多 3 条，每条不超过30字，写具体诉求（问价 / 问时效 / 问规格 / 催发货 / 要发票 / 售后）。'
            . '4) buyer_emotion：neutral=平稳、anxious=着急/催促、angry=明显不满；从语气判断，不确定就 neutral。'
            . '5) urgency：买家明确催、要求加急、投诉升级 → urgent；否则 normal。'
            . '6) 对话里出现价格、优惠、到货时间等承诺类内容时 needs_manual_confirm=true，否则 false。'
            . '7) 不要写内部字段名、不要写「AI」「模型」字样、不要输出表情符号。';
    }

    // ================================================================ 出参校验

    /**
     * @throws \RuntimeException
     */
    public function validator($decoded, array $input, array $ctx)
    {
        if (!is_array($decoded)) throw new \RuntimeException('模型输出不是对象');
        $intent = V6KefuAiPolicy::plain((string)($decoded['intent'] ?? ''));
        $intent = V6KefuAiPolicy::cut($intent, self::INTENT_MAX);
        if ($intent === '') throw new \RuntimeException('摘要为空');
        if (V6KefuAiPolicy::isSensitive($intent)) throw new \RuntimeException('摘要命中敏感词，已拦截');

        $points = [];
        foreach ((array)($decoded['key_points'] ?? []) as $p) {
            $p = V6KefuAiPolicy::cut(V6KefuAiPolicy::plain((string)$p), self::POINT_MAX);
            if ($p === '' || V6KefuAiPolicy::isSensitive($p)) continue;
            if (in_array($p, $points, true)) continue;
            $points[] = $p;
            if (count($points) >= self::POINTS_MAX) break;
        }

        $emotion = (string)($decoded['buyer_emotion'] ?? 'neutral');
        if (!in_array($emotion, self::EMOTIONS, true)) $emotion = 'neutral';
        $urgency = (string)($decoded['urgency'] ?? 'normal');
        if (!in_array($urgency, self::URGENCY, true)) $urgency = 'normal';

        // 模型自评 + 本平台红线扫描（价格/时效承诺）取并集，宁可多提醒运营
        $red = V6KefuAiPolicy::redline($intent . ' ' . implode(' ', $points));
        $manual = !empty($decoded['needs_manual_confirm']) || $red['hit'];

        return [
            'intent' => $intent,
            'key_points' => $points,
            'buyer_emotion' => $emotion,
            'buyer_emotion_text' => self::EMOTION_TEXT[$emotion],
            'urgency' => $urgency,
            'urgency_text' => self::URGENCY_TEXT[$urgency],
            'needs_manual_confirm' => $manual,
            'confirm_hint' => $red['hint'],
        ];
    }
}
