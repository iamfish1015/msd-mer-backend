<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 PII 脱敏支撑（统一口径，只增不改既有类）
// +----------------------------------------------------------------------
// | 铁律（老板任务书 2026-12-18）：
// |   手机号 138****1234（前 3 后 4，中间 4 个 *）
// |   地址   只保留到「区/县」（无区县退到「市」；再退保留前 2 字），后接 ****
// |   姓名   只留姓（首字），其余用 * 补齐（与 V6Support::maskName 同源）
// | 说明：手机号/姓名直接复用 V6Support（已上线口径，不另写一套）；
// |       本类只补 V6Support 未覆盖的：地址分级截断、自由文本内嵌 PII 清洗、支付流水号。
// | 只读：本类纯函数，不查库不写库。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6Pii
{
    /** 地址保留到区/县后追加的遮盖串 */
    const ADDR_TAIL = '****';

    /** 手机号（中国大陆 11 位 + 常见分隔符写法） */
    const RE_PHONE = '/1[3-9]\d{9}/';

    /** 身份证（18 位，末位可为 X） */
    const RE_IDCARD = '/\d{17}[\dXx]/';

    /** 银行卡（连续 12~19 位数字） */
    const RE_BANKCARD = '/\b\d{12,19}\b/';

    /** 邮箱 */
    const RE_EMAIL = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';

    /** 手机号脱敏（复用线上口径） */
    public static function phone($v): ?string
    {
        $s = trim((string)$v);
        if ($s === '') {
            return null;
        }
        return V6Support::maskPhone($s);
    }

    /** 姓名脱敏（只留姓，复用线上口径） */
    public static function name($v): ?string
    {
        $s = trim((string)$v);
        if ($s === '') {
            return null;
        }
        return V6Support::maskName($s);
    }

    /**
     * 地址脱敏：保留到区/县，街道门牌及之后一律 ****。
     * 规则（按优先级）：
     *   1) 出现「区」或「县」→ 截到该字（含），要求至少 2 字前缀；
     *   2) 否则出现「市」→ 截到该字（含）；
     *   3) 否则保留前 2 字 + ****（兜底，不返回原文）。
     * 返回 null 表示原值为空（缺数据，不用 0/空串兜底）。
     */
    public static function address($v): ?string
    {
        $s = trim((string)$v);
        if ($s === '') {
            return null;
        }
        // 统一全角空格/连续空白
        $s = (string)preg_replace('/[\s\x{3000}]+/u', '', $s);
        if (function_exists('mb_strlen') && mb_strlen($s, 'UTF-8') <= 2) {
            return mb_substr($s, 0, 1, 'UTF-8') . self::ADDR_TAIL;
        }

        foreach (['区', '县'] as $mark) {
            $pos = mb_strpos($s, $mark, 0, 'UTF-8');
            if ($pos !== false && $pos >= 1) {
                return mb_substr($s, 0, $pos + 1, 'UTF-8') . self::ADDR_TAIL;
            }
        }
        $pos = mb_strpos($s, '市', 0, 'UTF-8');
        if ($pos !== false && $pos >= 1) {
            return mb_substr($s, 0, $pos + 1, 'UTF-8') . self::ADDR_TAIL;
        }
        return mb_substr($s, 0, 2, 'UTF-8') . self::ADDR_TAIL;
    }

    /**
     * 自由文本内嵌 PII 清洗（订单操作记录 change_message、回调备注等）：
     * 手机号 → 前 3 后 4；身份证 → 前 3 后 3；银行卡 → 末 4；邮箱 → 首字***@域名。
     * 其余文本原样（不吞业务信息），只截长度。
     */
    public static function text($v, int $max = 200): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string)$v);
        if ($s === '') {
            return null;
        }

        $s = (string)preg_replace_callback(self::RE_PHONE, static function ($m) {
            $p = $m[0];
            return substr($p, 0, 3) . '****' . substr($p, -4);
        }, $s);

        $s = (string)preg_replace_callback(self::RE_IDCARD, static function ($m) {
            $p = $m[0];
            return substr($p, 0, 3) . str_repeat('*', 12) . substr($p, -3);
        }, $s);

        $s = (string)preg_replace_callback(self::RE_BANKCARD, static function ($m) {
            $p = $m[0];
            return str_repeat('*', max(0, strlen($p) - 4)) . substr($p, -4);
        }, $s);

        $s = (string)preg_replace_callback(self::RE_EMAIL, static function ($m) {
            $p = $m[0];
            $at = strpos($p, '@');
            if ($at === false) {
                return '***';
            }
            return mb_substr($p, 0, 1, 'UTF-8') . '***' . substr($p, $at);
        }, $s);

        if ($max > 0 && function_exists('mb_substr') && mb_strlen($s, 'UTF-8') > $max) {
            $s = mb_substr($s, 0, $max, 'UTF-8') . '…';
        }
        return $s;
    }

    /** 支付流水号：只留末 4 位（不足 4 位则全遮） */
    public static function transactionId($v): ?string
    {
        $s = trim((string)$v);
        if ($s === '') {
            return null;
        }
        if (strlen($s) <= 4) {
            return '****';
        }
        return '****' . substr($s, -4);
    }
}
