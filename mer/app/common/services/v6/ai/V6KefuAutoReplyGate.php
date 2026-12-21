<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 自动回复 · 三道闸（价格 / 时效 / 敏感词）+ 出站质量闸
// +----------------------------------------------------------------------
// | Linf 拍板（2026-12-22）：「AI 生成 → 过三道闸 → 通过才自动发」。
// |
// | 三道闸（与本项目 AI 客服 P0 同一套判定真源 V6KefuAiPolicy，不另造一套）：
// |   ① 价格闸：出现具体金额/折扣/优惠/包邮/赠品/活动价 → 不自动发；
// |   ② 时效闸：出现「明天到/保证/一定/48小时内发货/最晚/准时」→ 不自动发；
// |   ③ 敏感词闸：联系方式/脱离平台/违禁/辱骂/极限词 → 不自动发。
// | 任何一道不过 → 该条回复**整条丢弃**（不截断、不改写），转人工。
// |
// | 为什么自动回复要「拦」而不是「标记需人工确认」：
// |   话术推荐（P0）只是草稿，标记后运营还能改；自动回复是**直接发给买家**，发出去就收不回，
// |   所以这里只有「全过 → 发」「任一不过 → 转人工」两种结果。
// |
// | 额外质量闸（防止「闸门全过但话是废话/答非所问」）：
// |   · 空/过短（<6 字）/过长（>180 字，与 IM 单条上限一致）；
// |   · 不是中文（纯符号/字母）；
// |   · 含链接/手机号/证件号等 PII（说明模型越界收集信息）；
// |   · 含「转人工/找客服/人工处理」等把问题又推回去的话（自动回复应当直接答）；
// |   · 模型自报意图与规则命中意图不一致（答非所问）；
// |   · 置信度过低（<0.5）；
// |   · 没有依据（basis 必须来自知识库/平台政策）。
// |
// | 纯函数：不读库、不调模型。探针 / 影子回放 / 单元用例共用同一套判定。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6KefuAutoReplyGate
{
    /** 回复最短/最长（字） */
    const MIN_LEN = 6;
    const MAX_LEN = 180;

    /** 置信度下限 */
    const MIN_CONFIDENCE = 0.5;

    /** 依据白名单：自动回复必须有事实来源，不能纯 AI 编 */
    const BASIS_WHITELIST = ['kb', 'policy', 'fact'];

    /** 把问题推回人工的话术（自动回复里出现 = 等于没答，转人工更合适） */
    const PUSHBACK_WORDS = ['转人工', '找人工', '人工客服', '转接客服', '联系客服', '客服同事', '稍后回复您', '稍后给您回复'];

    /** 出站 PII 形态（命中即拦，避免 AI 向买家收集/复述隐私） */
    const PII_PATTERNS = [
        '/(?<!\d)1[3-9]\d{9}(?!\d)/u' => '手机号',
        '/(?<!\d)\d{17}[\dXx](?!\d)/u' => '证件号',
        '#https?://[^\s，。；、）)】\]"\'<>]+#iu' => '链接',
        '#[\w.+-]+@[\w-]+\.[\w.]+#u' => '邮箱',
        '/(?<!\d)\d{15,}(?!\d)/u' => '超长数字',
    ];

    /**
     * 三道闸 + 质量闸。
     *
     * @param string $reply 模型生成的回复
     * @param array  $ctx   intent（规则命中的意图 key）/ expected_intent（模型自报）/ confidence / basis
     * @return array{
     *   pass:bool, reasons:array<int,string>, label:string,
     *   price_hits:array<int,string>, delivery_hits:array<int,string>,
     *   sensitive:array<int,array{code:string,label:string,word:string}>, pii:array<int,string>,
     *   detail:array<string,bool>
     * }
     */
    public static function check(string $reply, array $ctx = []): array
    {
        $text = trim((string)$reply);
        $reasons = [];
        $detail = [];

        // ---------- 0) 出站质量闸 ----------
        $len = mb_strlen($text);
        if ($len === 0) {
            $reasons[] = 'empty';
            $detail['empty'] = true;
        } elseif ($len < self::MIN_LEN) {
            $reasons[] = 'too_short';
            $detail['too_short'] = true;
        } elseif ($len > self::MAX_LEN) {
            $reasons[] = 'too_long';
            $detail['too_long'] = true;
        }
        if ($text !== '' && !preg_match('/[\x{4e00}-\x{9fa5}]/u', $text)) {
            $reasons[] = 'not_chinese';
            $detail['not_chinese'] = true;
        }
        if ($text !== '' && self::hasPushback($text)) {
            $reasons[] = 'pushback';
            $detail['pushback'] = true;
        }

        // PII
        $pii = [];
        foreach (self::PII_PATTERNS as $p => $name) {
            if (@preg_match($p, $text, $m) && !empty($m[0])) $pii[] = $name;
        }
        if ($pii) {
            $reasons[] = 'pii';
            $detail['pii'] = true;
        }

        // ---------- ① 价格闸 ----------
        $red = V6KefuAiPolicy::redline($text);
        $priceHits = (array)($red['price_hits'] ?? []);
        if ($priceHits) {
            $reasons[] = 'price';
            $detail['price'] = true;
        }

        // ---------- ② 时效闸 ----------
        $deliveryHits = (array)($red['delivery_hits'] ?? []);
        if ($deliveryHits) {
            $reasons[] = 'delivery';
            $detail['delivery'] = true;
        }

        // ---------- ③ 敏感词闸 ----------
        $sensitive = V6KefuAiPolicy::scanSensitive($text);
        if ($sensitive) {
            $reasons[] = 'sensitive';
            $detail['sensitive'] = true;
        }

        // ---------- ④ 答非所问 / 无依据 ----------
        $expected = (string)($ctx['intent'] ?? '');
        $got = (string)($ctx['expected_intent'] ?? '');
        if ($expected !== '' && $got !== '' && $expected !== $got) {
            $reasons[] = 'intent_mismatch';
            $detail['intent_mismatch'] = true;
        }
        $basis = (string)($ctx['basis'] ?? '');
        if ($basis !== '' && !in_array($basis, self::BASIS_WHITELIST, true)) {
            $reasons[] = 'no_basis';
            $detail['no_basis'] = true;
        }
        $confidence = isset($ctx['confidence']) ? (float)$ctx['confidence'] : 1.0;
        if ($confidence < self::MIN_CONFIDENCE) {
            $reasons[] = 'low_confidence';
            $detail['low_confidence'] = true;
        }

        $reasons = array_values(array_unique($reasons));
        return [
            'pass' => $reasons === [],
            'reasons' => $reasons,
            'label' => self::reasonsText($reasons),
            'price_hits' => array_values($priceHits),
            'delivery_hits' => array_values($deliveryHits),
            'sensitive' => $sensitive,
            'pii' => $pii,
            'detail' => $detail,
        ];
    }

    /** 事实闸：知识库/政策条目本身含价格/时效承诺/敏感词的，不允许作为自动回复依据 */
    public static function factUsable(string $question, string $answer): bool
    {
        $t = trim($question . ' ' . $answer);
        if ($t === '') return false;
        $red = V6KefuAiPolicy::redline($t);
        if (!empty($red['price_hits']) || !empty($red['delivery_hits'])) return false;
        if (V6KefuAiPolicy::scanSensitive($t)) return false;
        return true;
    }

    /** 转人工原因的人话（运营/买家看得懂） */
    public static function reasonsText(array $reasons): string
    {
        $map = [
            'empty' => '生成内容为空',
            'too_short' => '内容过短',
            'too_long' => '内容过长',
            'not_chinese' => '内容不是中文',
            'pushback' => '把问题推回人工',
            'pii' => '含隐私/联系方式',
            'price' => '含价格/优惠承诺',
            'delivery' => '含时效承诺',
            'sensitive' => '命中敏感词',
            'intent_mismatch' => '答非所问',
            'no_basis' => '没有事实依据',
            'low_confidence' => '置信度不足',
        ];
        $out = [];
        foreach ($reasons as $r) $out[] = $map[$r] ?? $r;
        return implode('、', $out);
    }

    private static function hasPushback(string $text): bool
    {
        foreach (self::PUSHBACK_WORDS as $w) {
            if ($w !== '' && mb_strpos($text, $w) !== false) return true;
        }
        return false;
    }
}
