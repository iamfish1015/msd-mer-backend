<?php
// +----------------------------------------------------------------------
// | 每食达 · AiGateway（W6）· PII 白名单/脱敏 helper
// | 与 P0 `AiAssistFactsBuilder::redactText/scanPii/redactDeep` 同规则；
// | 网关层统一出口：出站（prompt）前扫描 + 入/出参脱敏 + 审计摘要脱敏。
// | 范围：手机号、18 位身份证、16–19 位长号码（银行卡）、URL、邮箱、微信号、带标签联系方式。
// | 不传：手机号/联系人姓名/微信号/证件图 URL/银行卡/税号/信用代码/uid/ip/ua/其他商户名（由各 task 白名单保证）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class AiPiiGuard
{
    /**
     * 敏感字段名（key-aware 脱敏：这些 key 下的字符串值一律替换为 [已脱敏]，避免字段名与值之间隔了引号导致正则漏检）。
     * 注意：不含通用 name/title/remark（业务文本由正则脱敏）。
     */
    const SENSITIVE_KEYS = [
        'phone', 'mobile', 'tel', 'telephone', 'contact_phone', 'contact_mobile', 'contact_tel',
        'wechat', 'wechat_id', 'contact_wechat', 'wechat_qr', 'qq',
        'id_card', 'id_card_no', 'idcard', 'id_number', 'id_no', 'idcard_no',
        'bank_account', 'bank_card', 'bank_card_no', 'tax_no', 'tax_number', 'credit_code',
        'contact_name', 'real_name', 'receiver_name', 'consignee', 'address', 'full_address', 'detail_address',
        'phone_number', 'user_phone', 'mer_phone', 'buyer_phone',
    ];

    /**
     * 规则与 P0 保持一致；如后续统一，P0 可改为调用本类。
     */
    public static function redactText(string $text): string
    {
        if ($text === '') return '';
        $t = $text;
        $t = preg_replace('/(?<!\d)1[3-9]\d{9}(?!\d)/u', '[手机号已脱敏]', $t);
        $t = preg_replace('/(?<!\d)\d{17}[\dXx](?!\d)/u', '[证件号已脱敏]', $t);
        $t = preg_replace('#https?://[^\s，。；、）)】\]"\'<>]+#iu', '[链接已省略]', $t);
        $t = preg_replace('#[\w.+-]+@[\w-]+\.[\w.]+#u', '[邮箱已省略]', $t);
        $t = preg_replace('#(?:微信号?|wechat|wx)\s*[:：]?\s*[A-Za-z][A-Za-z0-9_-]{4,}#iu', '[微信号已省略]', $t);
        $t = preg_replace('#(?<![A-Za-z0-9])wx[_-][A-Za-z0-9_-]{5,}#iu', '[微信号已省略]', $t);
        $t = preg_replace('#(?:联系电话|手机号码?|电话|微信|QQ)\s*[:：]?\s*[0-9A-Za-z_-]{5,}#u', '联系方式已脱敏', $t);
        $t = preg_replace('/(?<!\d)\d{16,19}(?!\d)/u', '[号码已脱敏]', $t);
        return (string)$t;
    }

    /** @return string[] 命中的敏感类型（空=通过） */
    public static function scanPii(string $text): array
    {
        $hits = [];
        if (preg_match('/(?<!\d)1[3-9]\d{9}(?!\d)/u', $text)) $hits[] = 'phone';
        if (preg_match('/(?<!\d)\d{17}[\dXx](?!\d)/u', $text)) $hits[] = 'id_card';
        if (preg_match('#https?://#iu', $text)) $hits[] = 'url';
        if (preg_match('#[\w.+-]+@[\w-]+\.[\w.]+#u', $text)) $hits[] = 'email';
        if (preg_match('/(?<!\d)\d{16,19}(?!\d)/u', $text)) $hits[] = 'long_number';
        if (preg_match('#(?:微信号?|wechat|wx)\s*[:：]?\s*[A-Za-z][A-Za-z0-9_-]{4,}#iu', $text)) $hits[] = 'wechat';
        if (preg_match('#(?<![A-Za-z0-9])wx[_-][A-Za-z0-9_-]{5,}#iu', $text)) $hits[] = 'wechat';
        return array_values(array_unique($hits));
    }

    /** 递归脱敏（数组/字符串；敏感 key 直接替换；自由文本走正则；用于入参副本、出参、审计摘要） */
    public static function redactDeep($value)
    {
        if (is_string($value)) return self::redactText($value);
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && in_array(strtolower($k), self::SENSITIVE_KEYS, true)) {
                    if (is_array($v)) {
                        $out[$k] = self::redactDeep($v);
                    } elseif ($v === null || $v === '') {
                        $out[$k] = $v;
                    } else {
                        $out[$k] = '[已脱敏]';
                    }
                    continue;
                }
                $out[$k] = self::redactDeep($v);
            }
            return $out;
        }
        return $value;
    }

    /** 白名单取字段（支持点路径，如 profile.license_name） */
    public static function pick(array $source, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $field = (string)$field;
            if (array_key_exists($field, $source)) {
                $out[$field] = $source[$field];
                continue;
            }
            if (strpos($field, '.') !== false) {
                $cur = $source;
                $ok = true;
                foreach (explode('.', $field) as $seg) {
                    if (!is_array($cur) || !array_key_exists($seg, $cur)) { $ok = false; break; }
                    $cur = $cur[$seg];
                }
                if ($ok) $out[$field] = $cur;
            }
        }
        return $out;
    }

    /** 扫描任意值（数组转 JSON）是否含 PII 模式 */
    public static function scanValue($value): array
    {
        if (is_string($value)) return self::scanPii($value);
        $json = self::canonicalJson($value);
        return self::scanPii($json);
    }

    /** 递归按键排序生成稳定 JSON（缓存键/摘要用） */
    public static function canonicalJson($value): string
    {
        $norm = self::normalizeForCanonical($value);
        $json = json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? 'null' : $json;
    }

    private static function normalizeForCanonical($value)
    {
        if (is_array($value)) {
            if (self::isList($value)) {
                return array_map([self::class, 'normalizeForCanonical'], $value);
            }
            ksort($value);
            foreach ($value as $k => $v) $value[$k] = self::normalizeForCanonical($v);
            return $value;
        }
        if (is_float($value)) return round($value, 8);
        return $value;
    }

    private static function isList(array $arr): bool
    {
        if (function_exists('array_is_list')) return array_is_list($arr);
        $i = 0;
        foreach ($arr as $k => $_) { if ($k !== $i++) return false; }
        return true;
    }

    /** 截断+脱敏的文本摘要（审计用） */
    public static function safeText(string $text, int $maxLen = 400): string
    {
        $s = preg_replace('/\s+/u', ' ', self::redactText($text));
        return mb_substr(trim((string)$s), 0, $maxLen);
    }

    /** 脱敏后的 JSON 预览（审计 input_preview 用） */
    public static function preview($value, int $maxLen = 400): string
    {
        $safe = self::redactDeep($value);
        return self::safeText(self::canonicalJson($safe), $maxLen);
    }
}
