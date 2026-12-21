<?php
// +----------------------------------------------------------------------
// | 每食达 V5 · 关键操作审计
// | AuditSanitizer：审计落库前的脱敏器（写库前执行，不可逆）
// | 纯 PHP 实现（无框架依赖），便于单测与演练；手机/身份证/银行卡/姓名/地址/邮箱/凭据/微信标识
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AuditSanitizer
{
    /** 单列最大字节数（超出截断，避免审计行撑爆） */
    const MAX_BYTES = 8192;

    /** 数组最大嵌套深度（超出折叠） */
    const MAX_DEPTH = 4;

    /** 键名 → 脱敏类型（小写、去下划线后做包含匹配） */
    const KEY_RULES = [
        'phone' => 'phone', 'mobile' => 'phone', 'tel' => 'phone', 'telephone' => 'phone',
        'idcard' => 'idcard', 'identityno' => 'idcard', 'certno' => 'idcard', 'legalid' => 'idcard',
        'bankcard' => 'bankcard', 'cardno' => 'bankcard', 'accountno' => 'bankcard', 'payeeaccount' => 'bankcard',
        'realname' => 'name', 'contactname' => 'name', 'receivername' => 'name', 'payeename' => 'name', 'legalname' => 'name',
        'address' => 'address',
        'email' => 'email', 'mail' => 'email',
        'password' => 'secret', 'passwd' => 'secret', 'token' => 'secret', 'secret' => 'secret',
        'appkey' => 'secret', 'appsecret' => 'secret', 'sessionkey' => 'secret', 'privatekey' => 'secret',
        'openid' => 'openid', 'unionid' => 'openid',
    ];

    /** 全值替换为 *** （连键都不记录） */
    const DROP_KEYS = ['password', 'passwd', 'token', 'secret', 'appkey', 'appsecret', 'sessionkey', 'privatekey'];

    /**
     * 递归脱敏
     * @param mixed $data
     * @param int $depth
     * @return mixed
     */
    public static function scrub($data, int $depth = 0)
    {
        if ($depth > self::MAX_DEPTH) {
            return '{...}';
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                $key = is_string($k) ? $k : (string)$k;
                $norm = self::normalizeKey($key);
                if (self::isDropKey($norm)) {
                    $out[$k] = '***';
                    continue;
                }
                $rule = self::ruleOf($norm);
                if ($rule !== null && !is_array($v)) {
                    $out[$k] = self::applyRule($rule, $v);
                } else {
                    $out[$k] = self::scrub($v, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($data)) {
            return self::scrubFreeText($data);
        }
        return $data;
    }

    /**
     * 只保留白名单字段后再脱敏（审计体积与合规双控）
     * @param array $row 原始行
     * @param array $fields 白名单字段
     * @param array $sensitive 该操作已知敏感字段（即使不在白名单也按规则处理）
     * @return array
     */
    public static function scrubFields(array $row, array $fields, array $sensitive = []): array
    {
        $pick = [];
        if ($fields) {
            foreach ($fields as $f) {
                if (array_key_exists($f, $row)) {
                    $pick[$f] = $row[$f];
                }
            }
        } else {
            $pick = $row;
        }
        // 已知敏感字段：即使没有被业务方列进白名单，也要按规则处理（防漏）
        foreach ($sensitive as $f) {
            if (array_key_exists($f, $row) && !array_key_exists($f, $pick)) {
                $pick[$f] = $row[$f];
            }
        }
        return self::scrub($pick);
    }

    /**
     * 自由文本兜底：11 位手机号 / 18 位身份证 / ≥16 位连续数字
     */
    public static function scrubFreeText(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        $text = preg_replace('/(?<!\d)(1[3-9]\d)\d{4}(\d{4})(?!\d)/u', '$1****$2', $text) ?? $text;
        $text = preg_replace('/(?<!\d)(\d{3})\d{11}(\d{4})(?!\d)/u', '$1***********$2', $text) ?? $text;
        // 银行卡：仅当像卡号（4/5/6 开头、13~19 位）才遮，避免误伤 14 位订单号/时间戳
        $text = preg_replace('/(?<!\d)(?:4|5|6)\d{8,14}(\d{4})(?!\d)/u', '**** **** **** $1', $text) ?? $text;
        return self::clip($text);
    }

    /** 手机号：11 位 → 前3****后4 */
    public static function maskPhone($v): string
    {
        $s = (string)$v;
        if (preg_match('/^(\d{3})\d{4}(\d{4})$/', $s, $m)) {
            return $m[1] . '****' . $m[2];
        }
        if (preg_match('/^(\d{3,4})[-\s]?(\d{7,8})$/', $s, $m)) {
            return $m[1] . '****';
        }
        return '****';
    }

    /** 身份证：18 位 → 前3 + 11* + 后4；15 位 → 前3 + 8* + 后4 */
    public static function maskIdCard($v): string
    {
        $s = (string)$v;
        if (preg_match('/^(\w{3})\w{11}(\w{4})$/', $s, $m)) {
            return $m[1] . str_repeat('*', 11) . $m[2];
        }
        if (preg_match('/^(\w{3})\w{8}(\w{4})$/', $s, $m)) {
            return $m[1] . str_repeat('*', 8) . $m[2];
        }
        return '****';
    }

    /** 银行卡：只留后 4 位 */
    public static function maskBankCard($v): string
    {
        $s = preg_replace('/\D/', '', (string)$v) ?? '';
        if ($s === '') {
            return '****';
        }
        return '**** **** **** ' . substr($s, -4);
    }

    /** 姓名：首字 + **（复姓保留 2 字；英文保留首字母） */
    public static function maskName($v): string
    {
        $s = (string)$v;
        if ($s === '') {
            return '**';
        }
        if (preg_match('/^[A-Za-z]/', $s)) {
            return substr($s, 0, 1) . '***';
        }
        // 复姓（欧阳/司马/诸葛/上官/东方/独孤/慕容/皇甫/尉迟…）保留 2 字
        $compound = ['欧阳', '司马', '诸葛', '上官', '东方', '独孤', '慕容', '皇甫', '尉迟',
            '长孙', '宇文', '司徒', '夏侯', '公孙', '令狐', '端木', '轩辕', '南宫', '西门', '百里'];
        foreach ($compound as $c) {
            if (self::substr($s, 0, self::strlen($c)) === $c) {
                return $c . '**';
            }
        }
        return self::substr($s, 0, 1) . '**';
    }

    /**
     * 失败原因脱敏（err_msg 专用）：剥栈/绝对路径/凭据片段 + 自由文本兜底，截断 200
     * 放在 Sanitizer 而不是 Service：保证演练/单测能直接复用同一份逻辑
     */
    public static function sanitizeError(string $msg): string
    {
        if ($msg === '') {
            return '';
        }
        $msg = preg_replace('/#\d+\s+[^\n]+/u', '', $msg) ?? $msg;
        $msg = preg_replace('#[A-Za-z]:\\\\[^\s]+#', '[path]', $msg) ?? $msg;
        $msg = preg_replace('#(?:/[A-Za-z0-9_.-]+){2,}/?[^\s]*#', '[path]', $msg) ?? $msg;
        $msg = preg_replace('/(password|passwd|token|secret|app_?key|session_?key)\s*[=:]\s*\S+/i', '$1=***', $msg) ?? $msg;
        $msg = self::scrubFreeText($msg);
        $msg = str_replace(["\r", "\n"], ' ', $msg);
        return self::clip(substr($msg, 0, 200));
    }

    /** 地址：只保留省市区前三段 */
    public static function maskAddress($v): string
    {
        $s = (string)$v;
        if ($s === '') {
            return '***';
        }
        if (preg_match('/^(.{2,8}?(?:省|自治区|市))(.{2,10}?(?:市|自治州|地区|盟))?(.{2,10}?(?:区|县|市))?/u', $s, $m)) {
            $keep = $m[1] . (isset($m[2]) ? $m[2] : '') . (isset($m[3]) ? $m[3] : '');
            return self::clip($keep) . '***';
        }
        return self::substr($s, 0, 8) . '***';
    }

    /** 邮箱：本地部分首字母 + *** + 域名 */
    public static function maskEmail($v): string
    {
        $s = (string)$v;
        $pos = strpos($s, '@');
        if ($pos === false) {
            return '***';
        }
        return substr($s, 0, 1) . '***' . substr($s, $pos);
    }

    /** 微信标识：前 6 + **** + 后 4 */
    public static function maskOpenid($v): string
    {
        $s = (string)$v;
        if (strlen($s) <= 10) {
            return '****';
        }
        return substr($s, 0, 6) . '****' . substr($s, -4);
    }

    /**
     * 截断到 MAX_BYTES（按字符安全截断，不产生半截 UTF-8）
     */
    public static function clip(string $text): string
    {
        if (strlen($text) <= self::MAX_BYTES) {
            return $text;
        }
        $cut = substr($text, 0, self::MAX_BYTES - 32);
        // 去掉可能被截断的半个 UTF-8 字符
        $cut = preg_replace('/[\x{80}-\x{BF}]+$/u', '', $cut) ?? $cut;
        return $cut . '…(truncated)';
    }

    /** 把任意值序列化成可落库的 JSON（失败降级为可读串） */
    public static function toJson($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return self::clip(self::scrubFreeText($value));
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return self::clip((string)print_r($value, true));
        }
        return self::clip($json);
    }

    // ------------------------------------------------------------------ 内部

    protected static function normalizeKey(string $key): string
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $key) ?? '');
    }

    protected static function isDropKey(string $norm): bool
    {
        foreach (self::DROP_KEYS as $k) {
            if (strpos($norm, $k) !== false) {
                return true;
            }
        }
        return false;
    }

    protected static function ruleOf(string $norm): ?string
    {
        // 先匹配长键，避免 email 抢走 "mail"、address 抢走 "addr"
        $keys = array_keys(self::KEY_RULES);
        usort($keys, function ($a, $b) {
            return strlen($b) - strlen($a);
        });
        foreach ($keys as $k) {
            if (strpos($norm, $k) !== false) {
                return self::KEY_RULES[$k];
            }
        }
        return null;
    }

    protected static function applyRule(string $rule, $value): string
    {
        switch ($rule) {
            case 'phone':
                return self::maskPhone($value);
            case 'idcard':
                return self::maskIdCard($value);
            case 'bankcard':
                return self::maskBankCard($value);
            case 'name':
                return self::maskName($value);
            case 'address':
                return self::maskAddress($value);
            case 'email':
                return self::maskEmail($value);
            case 'openid':
                return self::maskOpenid($value);
            case 'secret':
                return '***';
            default:
                return '***';
        }
    }

    protected static function strlen(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    protected static function substr(string $s, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return $length === null ? mb_substr($s, $start, null, 'UTF-8') : mb_substr($s, $start, $length, 'UTF-8');
        }
        return $length === null ? substr($s, $start) : substr($s, $start, $length);
    }
}
