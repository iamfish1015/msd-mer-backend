<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品驳回修正助手（W4）· 事实包 + 脱敏 + 模型入参
// | 边界（与 P0 一致）：
// |   - 只传业务文本摘要（商品名/详情/标签/驳回原因），不传商户名/联系人/手机号/证件图/包装图/图片视频 URL；
// |   - 出站前统一 redact（手机号/证件号/银行卡/邮箱/URL/微信号）+ scanPii 兜底闸门；
// |   - 不落原始 prompt/response；input_digest 为不可逆摘要。
// | 说明：本类不依赖 ThinkPHP，可在 CLI 单测中直接 require 使用。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiProductFixFactsBuilder
{
    /** 脱敏规则（顺序敏感：先 URL/邮箱，再证件/卡号，再手机/座机，最后微信号） */
    const PII_PATTERNS = [
        'url' => '~https?://[^\s<>"\'，。；、）)]+|www\.[^\s<>"\'，。；、）)]+~iu',
        'email' => '~[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}~u',
        'idcard' => '~(?<!\d)\d{17}[\dXx](?!\d)~u',
        'bankcard' => '~(?<!\d)\d{16,19}(?!\d)~u',
        'mobile' => '~(?<!\d)1[3-9]\d{9}(?!\d)~u',
        'landline' => '~(?<!\d)0\d{2,3}-?\d{7,8}(?!\d)~u',
        'wechat' => '~(?:微信|wechat|weixin|wx|vx|qq)\s*(?:号|群)?\s*[:：]?\s*[A-Za-z0-9_\-]{5,}~iu',
    ];

    const PII_REPLACE = [
        'url' => '[链接]',
        'email' => '[邮箱]',
        'idcard' => '[证件号]',
        'bankcard' => '[卡号]',
        'mobile' => '[手机号]',
        'landline' => '[电话]',
        'wechat' => '[联系方式]',
    ];

    /**
     * 合规必填项（与提交审核门禁同口径，2026-12-23 老板最终口径 2 项）：保质期/储存温度(storage←ext.storage_temp)；进口另需单证。
     * 包装图、净含量、产地、生产商、生产许可证号（SC）、执行标准（含产品标准证号）、品种、品牌为选填，不计入 missing；
     * 作为「建议填写」项在事实中回传（compliance.suggested），供 AI 提示「建议补充、不阻断提交」。
     */
    const COMPLIANCE_REQUIRED = [
        'shelf_life' => '保质期',
        'storage' => '储存温度（贮存条件）',
    ];

    /** 合规「建议填写」项（选填，不阻断提交；2026-12-23：除必填 3 项外全部选填） */
    const COMPLIANCE_SUGGESTED = [
        'packaging_image' => '包装图',
        'net_content' => '净含量',
        'origin' => '产地',
        'producer' => '生产商',
        'license_no' => '生产许可证号（SC）',
        'exec_standard' => '执行标准 / 产品标准号',
    ];

    /** UTF-8 安全截断（不依赖 mbstring，便于离线单测） */
    public static function uCut($text, $max)
    {
        $text = (string)$text;
        if ($max <= 0 || $text === '') return '';
        if (function_exists('mb_substr')) return mb_substr($text, 0, $max, 'UTF-8');
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) return substr($text, 0, $max);
        return implode('', array_slice($chars, 0, $max));
    }

    public static function uLen($text)
    {
        $text = (string)$text;
        if ($text === '') return 0;
        if (function_exists('mb_strlen')) return mb_strlen($text, 'UTF-8');
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return $chars === false ? strlen($text) : count($chars);
    }

    /** 单一字符串脱敏（可选截断） */
    public static function redactText($text, $max = 0)
    {
        $text = is_string($text) ? $text : (string)$text;
        if ($text === '') return '';
        foreach (self::PII_PATTERNS as $key => $re) {
            $replaced = preg_replace($re, self::PII_REPLACE[$key], $text);
            if ($replaced !== null) $text = $replaced;
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($max > 0) $text = self::uCut($text, $max);
        return $text;
    }

    /** 深度脱敏（数组递归；仅处理字符串值，保留结构） */
    public static function redactDeep($value)
    {
        if (is_string($value)) return self::redactText($value);
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::redactDeep($v);
            }
            return $out;
        }
        return $value;
    }

    /** 返回命中的 PII 类型名列表（空数组=未命中） */
    public static function scanPii($text)
    {
        $text = (string)$text;
        $hits = [];
        if ($text === '') return $hits;
        foreach (self::PII_PATTERNS as $key => $re) {
            if (preg_match($re, $text)) $hits[] = $key;
        }
        return $hits;
    }

    /** 详情 HTML → 纯文本（段落/换行保留，去标签与实体） */
    public static function plainText($html)
    {
        $html = (string)$html;
        if ($html === '') return '';
        $text = preg_replace('#<br\s*/?>#i', "\n", $html);
        $text = preg_replace('#</p\s*>#i', "\n", $text);
        $text = strip_tags((string)$text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_filter(array_map('trim', explode("\n", $text)), function ($v) {
            return $v !== '';
        });
        return implode("\n", $lines);
    }

    /** 合规缺项列表（用于规则话术；不含任何图片 URL） */
    public static function missingCompliance(array $ext)
    {
        $missing = [];
        foreach (self::COMPLIANCE_REQUIRED as $field => $label) {
            $value = $field === 'storage' ? ($ext['storage_temp'] ?? '') : ($ext[$field] ?? '');
            if (trim((string)$value) === '') $missing[] = $label;
        }
        if ((int)($ext['is_import'] ?? 0) === 1 && trim((string)($ext['import_docs'] ?? '')) === '') {
            $missing[] = '进口单证';
        }
        return $missing;
    }

    /** 合规「建议填写」缺项列表（选填，不阻断提交；只用于 AI 建议话术） */
    public static function suggestedCompliance(array $ext)
    {
        $out = [];
        foreach (self::COMPLIANCE_SUGGESTED as $field => $label) {
            if (trim((string)($ext[$field] ?? '')) === '') $out[] = $label;
        }
        return $out;
    }

    /**
     * 构建商品事实包（白名单字段 + 脱敏；不读商户表，不含商户名/联系人/手机/图片 URL）。
     * @param array $product eb_store_product 行
     * @param array $ext eb_meishida_product_ext 行
     * @param array $extra cate_name/cate_l1_name/content_text/sku_count/tier_count
     * @return array facts
     */
    public static function buildFacts(array $product, array $ext, array $extra = [])
    {
        $image = trim((string)($product['image'] ?? ''));
        $sliderRaw = trim((string)($product['slider_image'] ?? ''));
        $images = [];
        if ($image !== '') $images[$image] = true;
        if ($sliderRaw !== '') {
            foreach (explode(',', $sliderRaw) as $u) {
                $u = trim($u);
                if ($u !== '') $images[$u] = true;
            }
        }
        $contentText = (string)($extra['content_text'] ?? '');
        $contentLen = self::uLen($contentText);
        $contentExcerpt = self::redactText($contentText, 160);

        $compliance = [
            'net_content' => self::redactText((string)($ext['net_content'] ?? ''), 64),
            'shelf_life' => self::redactText((string)($ext['shelf_life'] ?? ''), 64),
            'storage' => self::redactText((string)($ext['storage_temp'] ?? ''), 64),
            'origin' => self::redactText((string)($ext['origin'] ?? ''), 64),
            'is_import' => (int)($ext['is_import'] ?? 0) === 1,
            'producer' => self::redactText((string)($ext['producer'] ?? ''), 64),
            'license_no' => self::redactText((string)($ext['license_no'] ?? ''), 64),
            'exec_standard' => self::redactText((string)($ext['exec_standard'] ?? ''), 64),
            'has_exec_standard' => trim((string)($ext['exec_standard'] ?? '')) !== '',
            'has_packaging_image' => trim((string)($ext['packaging_image'] ?? '')) !== '',
            'has_import_docs' => trim((string)($ext['import_docs'] ?? '')) !== '',
            'missing' => self::missingCompliance($ext),
            'suggested' => self::suggestedCompliance($ext),
        ];
        $cateName = self::redactText((string)($extra['cate_name'] ?? ''), 40);
        $cateL1 = self::redactText((string)($extra['cate_l1_name'] ?? ''), 40);
        $cateCode = trim((string)($product['cate_code'] ?? ''));
        $cateLabel = '';
        if ($cateName !== '') {
            $cateLabel = $cateL1 !== '' ? ($cateL1 . ' > ' . $cateName) : $cateName;
        } elseif ($cateCode !== '') {
            $cateLabel = $cateCode;
        }

        $frozen = [];
        foreach (['variety', 'brand_name', 'standard_no', 'shelf_life', 'storage_temp', 'exec_standard', 'glaze_rate', 'box_spec'] as $k) {
            $frozen[$k] = self::redactText((string)($ext[$k] ?? ''), 64);
        }

        return [
            'product' => [
                'id' => (int)($product['product_id'] ?? 0),
                'name' => self::redactText((string)($product['store_name'] ?? ''), 60),
                'name_len' => self::uLen(trim((string)($product['store_name'] ?? ''))),
                'summary' => self::redactText((string)($product['store_info'] ?? ''), 120),
                'keyword' => self::redactText((string)($product['keyword'] ?? ''), 80),
                'cate' => [
                    'id' => (int)($product['cate_id'] ?? 0),
                    'code' => $cateCode,
                    'label' => $cateLabel,
                    'name' => $cateName,
                    'l1' => $cateL1,
                ],
                'price' => number_format((float)($product['price'] ?? 0), 2, '.', ''),
                'ot_price' => number_format((float)($product['ot_price'] ?? 0), 2, '.', ''),
                'stock' => (int)($product['stock'] ?? 0),
                'unit_name' => self::redactText((string)($product['unit_name'] ?? ''), 16),
                'spec_type' => (int)($product['spec_type'] ?? 0),
                'image_count' => count($images),
                'has_video' => trim((string)($product['video_link'] ?? '')) !== '',
                'content_len' => $contentLen,
                'content_excerpt' => $contentExcerpt,
                'sku_count' => max(0, (int)($extra['sku_count'] ?? 0)),
                'tier_count' => max(0, (int)($extra['tier_count'] ?? 0)),
                'compliance' => $compliance,
                'frozen' => $frozen,
                'has_advantage' => trim((string)($ext['product_advantage'] ?? '')) !== '',
                'has_fit_store' => trim((string)($ext['fit_store'] ?? '')) !== '',
                'has_recommend' => trim((string)($ext['recommend_way'] ?? '')) !== '',
            ],
        ];
    }

    /**
     * 模型入参（只含脱敏业务事实 + 规则结论；不含 PII/URL/商户信息）。
     * @param array $facts buildFacts() 结果
     * @param string $reason 脱敏后的驳回原因
     * @param array $ruleRules AiProductFixRules::mapReason() 结果
     */
    public static function buildPayload(array $facts, $reason, array $ruleRules)
    {
        $items = [];
        foreach (($ruleRules['advice'] ?? []) as $a) {
            $items[] = [
                'id' => (string)($a['id'] ?? ''),
                'issue' => (string)($a['issue'] ?? ''),
                'why' => (string)($a['why'] ?? ''),
                'how' => (string)($a['how'] ?? ''),
                'target' => $a['target'] ?? [],
                'severity' => (string)($a['severity'] ?? 'mid'),
            ];
        }
        return [
            'task' => 'product.fix',
            'product' => $facts['product'] ?? [],
            'reject' => ['reason' => self::redactText((string)$reason, 200)],
            'rule_advice' => $items,
            'allowed_ids' => array_values(array_map(function ($a) {
                return (string)($a['id'] ?? '');
            }, $items)),
            'checklist' => array_values((array)($ruleRules['checklist'] ?? [])),
            'output_rules' => [
                'only_polish' => true,
                'may_change' => ['summary', 'items[].why', 'items[].how'],
                'must_not_change' => ['items[].id', 'items[].issue', 'items[].target', 'items[].severity', 'checklist'],
                'max_summary_chars' => 100,
                'max_why_chars' => 80,
                'max_how_chars' => 120,
            ],
        ];
    }

    /** 输入摘要（不可逆；用于缓存键与审计关联） */
    public static function digest(array $facts, $reason)
    {
        $canon = json_encode([
            'facts' => $facts,
            'reason' => self::redactText((string)$reason, 200),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($canon === false) $canon = serialize([$facts, $reason]);
        return substr(hash('sha256', $canon), 0, 32);
    }
}
