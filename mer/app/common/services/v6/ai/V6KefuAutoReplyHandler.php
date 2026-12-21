<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 自动回复 · 任务处理器（提示词 + 出参校验）
// +----------------------------------------------------------------------
// | 由 AiGateway::withHandler 注入（input_validator / prompt_builder / validator / degrade）。
// |
// | 这个 handler 与「话术推荐」handler 的口径差异（很重要）：
// |   · 话术推荐：给运营看，允许 3 条、允许标「需人工确认」；
// |   · 自动回复：**直接发买家**，所以只出 1 条、必须直接回答、不允许出现价格/时效/敏感词，
// |     模型自报 intent 必须与规则命中的 intent 一致（答非所问直接作废）。
// |
// | 出参 JSON 固定：{"intent":"...","reply":"...","basis":"kb|policy|fact","confidence":0.0}
// | 校验失败 → 抛 RuntimeException → 网关降级（不发送，转人工）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6KefuAutoReplyHandler
{
    const REPLY_MAX = 160;
    const INTENT_KEYS = [
        'business_hours', 'shipping_time', 'return_policy', 'invoice',
        'freight', 'moq', 'payment', 'delivery_area',
    ];

    // ================================================================ 入参守卫

    public function inputValidator(array $input, array $ctx): void
    {
        if (trim((string)($input['intent'] ?? '')) === '') {
            throw new \InvalidArgumentException('缺少 intent（8 类白名单意图）');
        }
        if (!in_array((string)$input['intent'], self::INTENT_KEYS, true)) {
            throw new \InvalidArgumentException('intent 不在 8 类白名单内');
        }
        if (trim((string)($input['buyer_message'] ?? '')) === '') {
            throw new \InvalidArgumentException('缺少买家消息');
        }
        if (empty($input['facts']) || !is_array($input['facts'])) {
            throw new \InvalidArgumentException('缺少可用话术依据（安全知识库为空）');
        }
    }

    // ================================================================ 提示词

    /**
     * @return array{system:string,user:string}
     */
    public function promptBuilder(array $input, array $ctx, array $def = []): array
    {
        $intent = (string)($input['intent'] ?? '');
        $facts = [];
        foreach ((array)($input['facts'] ?? []) as $f) {
            if (!is_array($f)) continue;
            $facts[] = [
                '问' => V6KefuAiPolicy::cut((string)($f['question'] ?? ''), 120),
                '答' => V6KefuAiPolicy::cut((string)($f['answer'] ?? ''), 400),
                '分类' => (string)($f['category'] ?? ''),
            ];
        }
        $payload = [
            '平台' => '每食达（冻品食材 B2B 平台）',
            '商家' => (string)($input['merchant_name'] ?? '每食达平台客服'),
            '本次只回答的问题类型' => V6KefuAutoReplyIntent::labelOf($intent) . '（' . $intent . '）',
            '买家原话' => V6KefuAiPolicy::cut((string)($input['buyer_message'] ?? ''), 120),
            '安全知识库（唯一事实来源，只允许用这里的内容作答）' => $facts,
            '最近对话（只用于理解语气，不要回答其它问题）' => array_values((array)($input['recent'] ?? [])),
        ];
        return [
            'system' => $this->systemPrompt(),
            'user' => '以下是本次自动回复的真实资料（业务中文 JSON）：'
                . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function systemPrompt(): string
    {
        return '你是每食达（冻品食材 B2B 平台）的在线客服自动回复。'
            . '你正在直接回复买家，买家会看到你的原话。'
            . '任务：只回答买家问的这一类问题，用知识库里的安全口径精简作答。'
            . '只输出一个 JSON 对象，不要解释、不要 Markdown、不要代码围栏，结构固定为：'
            . '{"intent":"8类意图key","reply":"给买家的回复（不超过120字）","basis":"kb|policy|fact","confidence":0.0}。'
            . '硬性要求：'
            . '1) intent 必须原样复制输入里的「本次只回答的问题类型」中的 key，不得改。'
            . '2) reply 只能用知识库「答」里的信息改写，不得新增知识库没有的事实；资料不足就把 reply 写成空字符串 ""（系统会转人工），不要编。'
            . '3) 不写任何具体金额、价格、折扣、优惠、赠品、包邮、免运费、运费金额。'
            . '4) 不写任何到货/发货时间承诺（明天、今天、当天、次日、48小时、保证、一定、最晚、准时都禁止）；只说「以订单页/结算页为准」。'
            . '5) 不写联系方式（微信/电话/QQ/二维码/转账/支付宝/红包），不引导脱离平台交易。'
            . '6) 不写广告法极限词（国家级/最高级/最佳/第一/百分百）。'
            . '7) 不说自己是人工客服、不说「转人工」；回复要像平台客服的正式答复，简短、专业、不用表情。'
            . '8) 如果这个问题其实需要查订单/议价/售后判定，reply 写成空字符串 ""（系统会转人工）。';
    }

    // ================================================================ 出参校验

    /**
     * @throws \RuntimeException
     */
    public function validator($decoded, array $input, array $ctx)
    {
        if (!is_array($decoded)) throw new \RuntimeException('模型输出不是对象');
        $reply = V6KefuAiPolicy::plain((string)($decoded['reply'] ?? ''));
        $reply = V6KefuAiPolicy::cut($reply, self::REPLY_MAX);
        if ($reply === '') throw new \RuntimeException('缺少 reply');

        $intent = (string)($decoded['intent'] ?? '');
        if (!in_array($intent, self::INTENT_KEYS, true)) $intent = '';

        $basis = (string)($decoded['basis'] ?? 'kb');
        if (!in_array($basis, ['kb', 'policy', 'fact'], true)) $basis = 'kb';

        $confidence = (float)($decoded['confidence'] ?? 0.7);
        if ($confidence < 0) $confidence = 0.0;
        if ($confidence > 1) $confidence = 1.0;

        return [
            'intent' => $intent,
            'reply' => $reply,
            'basis' => $basis,
            'confidence' => round($confidence, 2),
        ];
    }
}
