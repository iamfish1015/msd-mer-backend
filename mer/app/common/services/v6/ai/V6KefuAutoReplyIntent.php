<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 自动回复 · 8 类白名单意图识别（纯规则，不调模型）
// +----------------------------------------------------------------------
// | Linf 拍板（2026-12-22）：「自动回复：开，全开放，不要跑灰度」。
// | 但「全开放」不等于「什么都答」——只回这 8 类简单问题，**其他一律转人工**：
// |   1 营业时间  2 发货时效  3 退换政策  4 发票
// |   5 运费      6 起订量    7 支付方式  8 配送范围
// |
// | 为什么用规则而不是让模型自己判断能不能答：
// |   · 白名单是「准不准自动发」的第一道闸，必须是确定性的、可回归的（模型今天说能、明天说不能 = 事故）；
// |   · 规则命中不了/拿不准 → 直接转人工，**宁可不回，不要回错**；
// |   · 零 token、零延迟：非白名单消息根本不进模型，省钱也省事故。
// |
// | 判定顺序（任何一步命中即转人工）：
// |   ① 明显复杂/非白名单信号（价格、订单、退款、售后进度、投诉、人工、改地址、议价…）
// |   ② 多意图（一句话问了两类以上）→ 转人工（AI 不应替商家做多事实拼接）
// |   ③ 超长消息（>60 字，通常夹带订单/商品/议价上下文）→ 转人工
// |   ④ 8 类关键词打分：最高分 >= 2 且领先第二类 >= 1 → 命中；否则转人工
// |
// | 纯函数：不读库、不调模型，便于单测与影子回放。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6KefuAutoReplyIntent
{
    /** 8 类白名单（key => [中文名, 关键词权重组, 知识库分类]） */
    const INTENTS = [
        'business_hours' => [
            'label' => '营业时间',
            'category' => '常见问题',
            'keywords' => [
                '营业时间' => 3, '上班时间' => 3, '下班时间' => 3, '在线时间' => 3, '客服时间' => 3,
                '几点上班' => 3, '几点下班' => 3, '几点开门' => 3, '工作时间' => 3, '什么时候有人' => 3,
                '人工客服时间' => 3, '客服在吗' => 2, '有人吗' => 2, '在不在' => 2, '营业' => 2, '上班' => 1,
            ],
        ],
        'shipping_time' => [
            'label' => '发货时效',
            'category' => '发货时效',
            'keywords' => [
                '什么时候发货' => 3, '多久发货' => 3, '几天发货' => 3, '什么时候到' => 3, '多久能到' => 3,
                '几天能到' => 3, '发货时间' => 3, '发货时效' => 3, '物流时间' => 3, '几天到' => 3,
                '多久到' => 3, '什么时候发' => 3, '什么时候能到' => 3, '今天能发' => 2, '明天能发' => 2,
                '发货' => 1, '时效' => 1, '出库' => 1,
            ],
        ],
        'return_policy' => [
            'label' => '退换政策',
            'category' => '退换售后',
            'keywords' => [
                '退换货' => 3, '退换政策' => 3, '支持退' => 3, '能退吗' => 3, '可以退吗' => 3, '怎么退货' => 3,
                '怎么退换' => 3, '退货政策' => 3, '售后政策' => 3, '化冻' => 2, '破损' => 2, '少件' => 2,
                '质量问题' => 2, '坏了' => 2, '退换' => 2, '退货' => 2, '换货' => 2,
            ],
        ],
        'invoice' => [
            'label' => '发票',
            'category' => '发票',
            'keywords' => [
                '开发票' => 3, '能开票' => 3, '开票吗' => 3, '发票怎么开' => 3, '怎么开票' => 3, '电子发票' => 3,
                '专票' => 2, '普票' => 2, '税号' => 2, '发票抬头' => 2, '报销' => 2, '发票' => 2,
            ],
        ],
        'freight' => [
            'label' => '运费',
            'category' => '运费',
            'keywords' => [
                '运费怎么算' => 3, '运费多少' => 3, '邮费怎么算' => 3, '快递费怎么算' => 3, '配送费怎么算' => 3,
                '包邮吗' => 3, '免运费吗' => 3, '满多少包邮' => 3, '运费' => 2, '邮费' => 2, '快递费' => 2,
                '配送费' => 2, '包邮' => 2, '免运' => 2,
            ],
        ],
        'moq' => [
            'label' => '起订量',
            'category' => '常见问题',
            'keywords' => [
                '起订量' => 3, '最小起订' => 3, '多少起订' => 3, '几件起' => 3, '几箱起' => 3, '起订' => 3,
                '混批' => 3, '能混批吗' => 3, '批量起订' => 3, 'moq' => 3, '采购量' => 2, '最少买多少' => 3,
            ],
        ],
        'payment' => [
            'label' => '支付方式',
            'category' => '支付',
            'keywords' => [
                '支付方式' => 3, '怎么付款' => 3, '怎么支付' => 3, '支持哪些支付' => 3, '能对公吗' => 3,
                '对公付款' => 3, '余额支付' => 3, '在线支付' => 3, '可以转账吗' => 2, '支付' => 1, '付款' => 1,
            ],
        ],
        'delivery_area' => [
            'label' => '配送范围',
            'category' => '配送范围',
            'keywords' => [
                '配送范围' => 3, '送到哪里' => 3, '配送到哪' => 3, '能送到吗' => 3, '覆盖哪些城市' => 3,
                '同城配送' => 3, '配送地区' => 3, '偏远地区' => 3, '能配送到' => 3, '送不送' => 2, '配送' => 1,
            ],
        ],
    ];

    /**
     * 一票否决：出现这些信号说明不是 8 类简单问题（或问法复杂到必须人工）。
     * 顺序上先判否决，再看白名单——避免「多少钱 + 发票」被误判成发票题。
     */
    const HARD_STOP = [
        // 价格/议价/优惠（价格红线：自动回复不报价）
        '多少钱', '什么价', '价格', '报价', '批发价', '底价', '最低价', '优惠', '折扣', '活动价', '便宜',
        '让价', '议价', '能少点', '优惠券', '满减', '立减', '返现', '赠品', '样品价',
        // 订单/物流单号/进度（必须查具体订单）
        '订单号', '我的订单', '查订单', '物流单号', '快递单号', '单号', '到哪了', '到哪里了', '物流信息', '催单',
        '催一下', '加急', '改地址', '改收货', '取消订单', '修改订单',
        // 退款/售后进度/赔偿（责任判断）
        '退款', '退款进度', '退款到哪', '售后进度', '申请退款', '赔偿', '赔付', '理赔', '投诉', '举报',
        // 人工/投诉/复杂沟通
        '人工', '转人工', '找客服', '投诉', '差评', '曝光', '合同', '账期', '回款', '合作', '代理', '加盟',
        // 具体开票资料（要收集税号/抬头，属人工流程）
        '抬头是', '税号是', '开票信息',
        // 商品/规格/库存/生产日期（要求具体商品事实）
        '商品id', '产品id', '规格', '库存', '生产日期', '保质期', '配料', '成分', '产地',
    ];

    /** 消息长度上限（超过视为复杂会话，转人工） */
    const MAX_LEN = 60;

    /** 命中阈值：最高分；以及领先第二名的差值 */
    const MIN_SCORE = 2.0;
    const MIN_GAP = 1.0;

    /**
     * 识别 8 类白名单意图。
     *
     * @param string $text 买家最近一条文字消息
     * @return array{
     *   ok:bool, intent:string, label:string, category:string, score:float,
     *   reason:string, hits:array<int,string>
     * } reason 取值：matched / empty / hard_stop / too_long / multi_intent / low_score
     */
    public static function classify(string $text): array
    {
        $raw = trim((string)$text);
        $t = self::norm($raw);
        if ($t === '') {
            return self::result(false, '', '', '', 0, 'empty', []);
        }
        if (mb_strlen($raw) > self::MAX_LEN) {
            return self::result(false, '', '', '', 0, 'too_long', []);
        }
        // ① 一票否决
        foreach (self::HARD_STOP as $w) {
            if ($w !== '' && mb_strpos($t, self::norm($w)) !== false) {
                return self::result(false, '', '', '', 0, 'hard_stop', [$w]);
            }
        }

        // ② 逐类打分（同一关键词只算一次，取最高权重）
        $scores = [];
        $hits = [];
        foreach (self::INTENTS as $key => $def) {
            $score = 0.0;
            $hit = [];
            foreach ($def['keywords'] as $kw => $weight) {
                $needle = self::norm($kw);
                if ($needle === '') continue;
                if (mb_strpos($t, $needle) !== false) {
                    $score += (float)$weight;
                    $hit[] = (string)$kw;
                }
            }
            if ($score > 0) {
                $scores[$key] = $score;
                $hits[$key] = array_values(array_unique($hit));
            }
        }
        if (!$scores) {
            return self::result(false, '', '', '', 0, 'low_score', []);
        }
        arsort($scores);
        $keys = array_keys($scores);
        $top = (string)$keys[0];
        $topScore = (float)$scores[$top];
        $second = isset($keys[1]) ? (float)$scores[$keys[1]] : 0.0;

        // ③ 多意图：两类都过阈值 → 转人工（AI 不拼多事实）
        if ($second >= self::MIN_SCORE) {
            return self::result(false, '', '', '', $topScore, 'multi_intent', array_merge($hits[$top] ?? [], $hits[$keys[1]] ?? []));
        }
        // ④ 分数/领先不够 → 转人工
        if ($topScore < self::MIN_SCORE || ($topScore - $second) < self::MIN_GAP) {
            return self::result(false, '', '', '', $topScore, 'low_score', $hits[$top] ?? []);
        }

        return self::result(
            true,
            $top,
            (string)self::INTENTS[$top]['label'],
            (string)self::INTENTS[$top]['category'],
            $topScore,
            'matched',
            $hits[$top] ?? []
        );
    }

    /** 把一段文本归一到可匹配形态：去空白/标点、全角转半角、小写 */
    public static function norm(string $s): string
    {
        $s = trim((string)$s);
        if ($s === '') return '';
        $s = mb_convert_kana($s, 'as', 'UTF-8'); // 全角字母数字标点 → 半角
        $s = mb_strtolower($s, 'UTF-8');
        $s = (string)preg_replace('/[\s\x{3000}]+/u', '', $s);
        $s = (string)preg_replace('/[，。！？、；：,.!?;:（）()【】\[\]“”"\'‘’~～\-—…]+/u', '', $s);
        return trim($s);
    }

    /** 取某意图的知识库分类（用于选安全话术） */
    public static function categoryOf(string $intent): string
    {
        return (string)(self::INTENTS[$intent]['category'] ?? '');
    }

    public static function labelOf(string $intent): string
    {
        return (string)(self::INTENTS[$intent]['label'] ?? '');
    }

    private static function result(bool $ok, string $intent, string $label, string $category, float $score, string $reason, array $hits): array
    {
        return [
            'ok' => $ok,
            'intent' => $intent,
            'label' => $label,
            'category' => $category,
            'score' => round($score, 2),
            'reason' => $reason,
            'hits' => array_values($hits),
        ];
    }
}
