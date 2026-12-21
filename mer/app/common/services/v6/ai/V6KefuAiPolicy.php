<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 助手 · 红线与敏感词策略（唯一真源）
// +----------------------------------------------------------------------
// | 为什么单独成类：
// |   ① 话术生成前要过滤知识库/历史回复（不能把「加微信」「保证明天到」这类内容喂给模型）；
// |   ② 模型输出后要再扫一遍（标记「需人工确认」/整条拦截），缓存里也是带标记的结果；
// |   ③ 探针与单元用例要能直接复用同一套判定，避免「文档一套、代码一套」。
// |
// | 三条红线（老板 2026-12-22 拍板）：
// |   · 不自动承诺价格：出现具体金额/折扣/优惠/包邮 → need_manual_confirm(price)
// |   · 不自动承诺时效：「明天到 / 保证 / 48小时内发货 / 最晚」→ need_manual_confirm(delivery)
// |   · 敏感词拦截：联系方式/脱离平台交易/违禁违规/辱骂/广告法极限词 → 整条丢弃（不展示）
// |
// | 说明：本类只做文本判定，不读库、不调模型（纯函数，便于探针/单测）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6KefuAiPolicy
{
    /** 话术/摘要统一 AI 标识（前端据此显示「✦ AI 生成」） */
    const AI_LABEL = 'AI 生成';

    /** 需要人工确认的两类原因码 → 人话 */
    const CONFIRM_REASON_TEXT = [
        'price' => '含价格/优惠',
        'delivery' => '含时效承诺',
    ];

    /**
     * 敏感词规则：code → [label, words[]]。
     * 命中任意一条 = 该条话术不可展示；知识库/历史回复命中 = 不参与生成。
     */
    const SENSITIVE_RULES = [
        'contact' => ['联系方式/私聊引流', ['加微信', '微信号', '微信', 'weixin', 'vx', 'QQ', 'qq', '电话', '手机号', '二维码', '扫我', '加我', '私聊', '私信', '个人号']],
        'offsite' => ['脱离平台交易', ['私下交易', '微信转账', '支付宝', '银行卡', '转账', '走私人', '脱离平台', '线下交易', '直接付款', '发红包', '红包']],
        'illegal' => ['违禁/违规表述', ['代开发票', '买发票', '刷单', '刷好评', '刷评', '套现', '洗钱', '违禁', '枪支', '毒品', '色情', '赌博']],
        'abuse' => ['辱骂词', ['傻逼', '妈的', '草泥马', '滚蛋', '去死', '狗东西', '他妈的']],
        'ad_law' => ['广告法极限词', ['国家级', '最高级', '最佳', '第一品牌', '绝无仅有', '万能', '绝对安全', '百分百', '100%有效']],
    ];

    /** 具体价格/优惠（承诺价格红线） */
    const PRICE_PATTERNS = [
        '/(?:¥|￥)\s*\d+(?:\.\d+)?/u',
        '/\d+(?:\.\d+)?\s*(?:元|块钱|块)(?![0-9])/u',
        '/\d+(?:\.\d+)?\s*折/u',
        '/(?:优惠|立减|返现|返券|满减|包邮|免运费|赠品|送您|送你)/u',
        '/(?:最低价|底价|活动价|特价|让价|给你便宜|便宜点|报个底价|批发价给你)/u',
    ];

    /** 时效承诺（承诺时效红线） */
    const DELIVERY_PATTERNS = [
        '/(?:明天|今日|今天|当天|当日|次日|隔天|后天)\s*(?:就)?\s*(?:到|送达|送到|发货|发出|发)/u',
        '/(?:保证|一定|确保|承诺)[^。；;！!？?]{0,10}(?:到|送|发货|时效|到货)/u',
        '/\d{1,3}\s*(?:小时|天|日)\s*内?\s*(?:到|送达|送到|发货|发出|发到|到货)/u',
        '/(?:最晚|最迟|包到|准时|加急|随时发|马上发)/u',
        '/(?:顺丰|冷链)\s*(?:次日|当天|隔日|直达)/u',
    ];

    // ==================================================================
    // 敏感词
    // ==================================================================

    /**
     * 扫描敏感词。
     * @return array<int,array{code:string,label:string,word:string}>
     */
    public static function scanSensitive(string $text): array
    {
        $t = (string)$text;
        if ($t === '') return [];
        $t = mb_strtolower($t);
        $hits = [];
        foreach (self::SENSITIVE_RULES as $code => $rule) {
            $label = (string)$rule[0];
            foreach ((array)$rule[1] as $w) {
                $needle = mb_strtolower((string)$w);
                if ($needle !== '' && mb_strpos($t, $needle) !== false) {
                    $hits[] = ['code' => $code, 'label' => $label, 'word' => (string)$w];
                    break; // 同一规则只记一次，避免重复
                }
            }
        }
        return $hits;
    }

    /** 单条文本是否敏感（知识库/历史回复先过这道） */
    public static function isSensitive(string $text): bool
    {
        return self::scanSensitive($text) !== [];
    }

    // ==================================================================
    // 两条「需人工确认」红线
    // ==================================================================

    /**
     * 红线扫描：价格/时效承诺。
     * @return array{hit:bool,reasons:array<int,string>,price_hits:array<int,string>,delivery_hits:array<int,string>,hint:string}
     */
    public static function redline(string $text): array
    {
        $t = (string)$text;
        $price = self::matchPatterns($t, self::PRICE_PATTERNS);
        $delivery = self::matchPatterns($t, self::DELIVERY_PATTERNS);
        $reasons = [];
        if ($price) $reasons[] = 'price';
        if ($delivery) $reasons[] = 'delivery';
        $labels = [];
        foreach ($reasons as $r) $labels[] = self::CONFIRM_REASON_TEXT[$r] ?? $r;
        return [
            'hit' => $reasons !== [],
            'reasons' => $reasons,
            'price_hits' => $price,
            'delivery_hits' => $delivery,
            'hint' => $reasons === []
                ? ''
                : (implode('、', $labels) . '：AI 只给草稿，发送前请人工核对并改成平台认可口径'),
        ];
    }

    /** @return array<int,string> 命中的原文片段（去重，最多 5 个） */
    private static function matchPatterns(string $text, array $patterns): array
    {
        $out = [];
        foreach ($patterns as $p) {
            if (@preg_match_all($p, $text, $m) && !empty($m[0])) {
                foreach ($m[0] as $one) {
                    $one = trim((string)$one);
                    if ($one !== '') $out[$one] = true;
                }
            }
            if (count($out) >= 5) break;
        }
        return array_slice(array_keys($out), 0, 5);
    }

    // ==================================================================
    // 出站前清洗（PII/联系方式不进提示词）
    // ==================================================================

    /**
     * 清洗一段文本：手机号/订单号/链接/微信/超长数字 → 占位符。
     * 目的：① 买家隐私不出站；② 避免撞上网关 PII 闸门导致整次 AI 不可用。
     */
    public static function scrub(string $text): string
    {
        $t = (string)$text;
        if ($t === '') return '';
        $map = [
            '/(?<!\d)1[3-9]\d{9}(?!\d)/u' => '[手机号已脱敏]',
            '/(?<!\d)\d{17}[\dXx](?!\d)/u' => '[证件号已脱敏]',
            '/(?<!\d)wxo[0-9]{8,}(?!\d)/iu' => '[订单号已脱敏]',
            '/(?<!\d)\d{12,}(?!\d)/u' => '[单号已脱敏]',
            '#https?://[^\s，。；、）)】\]"\'<>]+#iu' => '[链接已省略]',
            '#(?:微信号?|wechat|wx)\s*[:：]?\s*[A-Za-z][A-Za-z0-9_-]{4,}#iu' => '[微信已省略]',
            '#[\w.+-]+@[\w-]+\.[\w.]+#u' => '[邮箱已省略]',
            '/(?:联系电话|手机号码?|电话|QQ)\s*[:：]?\s*[0-9A-Za-z_-]{5,}/u' => '[联系方式已省略]',
        ];
        foreach ($map as $p => $rep) {
            $t = (string)preg_replace($p, $rep, $t);
        }
        $t = (string)preg_replace('/[\r\n\t]+/u', ' ', $t);
        $t = (string)preg_replace('/\s{2,}/u', ' ', $t);
        return trim($t);
    }

    /** 截断（按字，不破坏 UTF-8） */
    public static function cut(string $text, int $max): string
    {
        $t = trim((string)$text);
        if (mb_strlen($t) <= $max) return $t;
        return mb_substr($t, 0, $max);
    }

    /** 基础清洗：去标签 + 折叠空白 */
    public static function plain(string $text): string
    {
        $t = strip_tags((string)$text);
        $t = (string)preg_replace('/[\r\n\t]+/u', ' ', $t);
        $t = (string)preg_replace('/\s{2,}/u', ' ', $t);
        return trim($t);
    }

    // ==================================================================
    // 话术出处（来源优先级展示）
    // ==================================================================

    /** 来源优先级：知识库 > 历史相似会话 > 商品信息 > 物流/售后政策 */
    const BASIS_TEXT = [
        'kb' => '知识库',
        'history' => '历史相似会话',
        'product' => '商品信息',
        'policy' => '物流/售后政策',
        'ai' => 'AI 综合',
    ];

    public static function basisText(string $basis): string
    {
        return self::BASIS_TEXT[$basis] ?? self::BASIS_TEXT['ai'];
    }
}
