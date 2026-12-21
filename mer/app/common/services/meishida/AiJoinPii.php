<?php
// +----------------------------------------------------------------------
// | 每食达 · 入驻 AI 陪跑/补件助手：出站脱敏 + PII 扫描 + 入参白名单
// | 边界：
// |   - 只做文本脱敏/扫描，不落盘、不打印；
// |   - 手机号/证件号/银行卡/税号/地址/微信/QQ/邮箱/URL/联系人/uid 不传模型、不进日志；
// |   - 证件图/图片 URL/文件/base64 永不进入本模块入参（join-material-check 只收槽位/宽高/字节）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiJoinPii
{
    const RE_PHONE = '/(?<!\d)1[3-9]\d{9}(?!\d)/u';
    const RE_IDCARD = '/(?<!\d)\d{17}[\dXx](?!\d)/u';
    const RE_TAX = '/(?<![0-9A-Za-z])(?:91|92|93|51|52|53)[0-9A-Z]{16}(?![0-9A-Za-z])/u';
    const RE_BANK = '/(?<!\d)\d{16,19}(?!\d)/u';
    const RE_ALNUM18 = '/(?<![0-9A-Za-z])[0-9A-Z]{18}(?![0-9A-Za-z])/u';
    const RE_URL = '#https?://[^\s，。；、）)】\]"\'<>]+#iu';
    const RE_EMAIL = '#[\w.+-]+@[\w-]+\.[\w.]+#u';
    const RE_WECHAT = '#(?:微信号?|wechat|wx|vx|v信)\s*[:：]?\s*[A-Za-z][A-Za-z0-9_-]{4,19}#iu';
    const RE_QQ = '#(?:QQ|qq)\s*[:：]?\s*[1-9]\d{4,11}#u';
    const RE_CONTACT_LABEL = '#(?:联系电话|手机号码?|电话|联系方式|手机)\s*[:：]?\s*[0-9A-Za-z_\-]{5,}#u';
    const RE_UID = '#(?:uid|user_id|用户id|用户ID|用户编号)\s*[:：=]?\s*\d{1,12}#iu';
    // 地址：① 带冒号标注（地址：XX…）② 无冒号但紧跟省市/路街号等地址特征
    const RE_ADDR_LABEL = '#(?:地址|住址|收货地址|门店地址|经营地址)\s*[:：]\s*[^\n，。；;]{2,80}#u';
    const RE_ADDR_LABEL2 = '#(?:地址|住址|收货地址|门店地址|经营地址)\s*(?:在|位于|是)?\s*[\x{4e00}-\x{9fa5}]{2,8}(?:省|市|区|县|路|街|号)[^\n，。；;]{0,60}#u';
    const RE_ADDR_ROAD = '#(?:[\x{4e00}-\x{9fa5}]{2,8}(?:省|自治区))?[\x{4e00}-\x{9fa5}]{2,8}市[\x{4e00}-\x{9fa5}]{2,8}(?:区|县|旗|镇|街道)(?:[\x{4e00}-\x{9fa5}A-Za-z0-9\-]{0,20}(?:路|街|大道|巷|弄|号|村|小区|花园|大厦|广场|园|栋|楼|单元|室|层))+#u';
    const RE_ADDR_ROAD2 = '#[\x{4e00}-\x{9fa5}]{2,8}(?:路|街|大道|巷|弄)[\dA-Za-z\x{4e00}-\x{9fa5}]{1,12}号(?:[\x{4e00}-\x{9fa5}A-Za-z0-9]{0,10}(?:室|栋|楼|单元|层))?#u';

    /** 原始文本清洗（不脱敏；仅去标签/控制符/截断；用于店名规则检测与入参白名单） */
    public static function cleanRaw($value, int $max = 200): string
    {
        if (!is_string($value) && !is_numeric($value)) return '';
        $s = (string)$value;
        $s = preg_replace('/<[^>]{0,300}>/u', '', $s);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s);
        $s = trim((string)$s);
        $max = max(1, $max);
        return mb_substr($s, 0, $max);
    }

    /** 文本脱敏：手机号/证件号/税号/银行卡/URL/邮箱/微信/QQ/联系人/uid/地址 */
    public static function redactText(string $text, bool $withAddress = true): string
    {
        if ($text === '') return '';
        $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $t = (string)$t;
        $t = (string)preg_replace(self::RE_PHONE, '[手机号已脱敏]', $t);
        $t = (string)preg_replace(self::RE_IDCARD, '[证件号已脱敏]', $t);
        $t = (string)preg_replace(self::RE_TAX, '[税号已脱敏]', $t);
        $t = (string)preg_replace(self::RE_BANK, '[银行卡号已脱敏]', $t);
        $t = (string)preg_replace(self::RE_ALNUM18, '[编号已脱敏]', $t);
        $t = (string)preg_replace(self::RE_URL, '[链接已省略]', $t);
        $t = (string)preg_replace(self::RE_EMAIL, '[邮箱已省略]', $t);
        $t = (string)preg_replace(self::RE_WECHAT, '[微信号已脱敏]', $t);
        $t = (string)preg_replace(self::RE_QQ, '[QQ已脱敏]', $t);
        $t = (string)preg_replace(self::RE_CONTACT_LABEL, '联系方式已脱敏', $t);
        $t = (string)preg_replace(self::RE_UID, '[uid已省略]', $t);
        // 联系人姓名（标注式）：联系人张三 / 姓名：李四；避免误伤「联系人电话/信息」等词
        $stop = ['信息', '电话', '手机', '微信', '方式', '姓名', '地址', '号码', '联系', '邮箱'];
        $t = (string)preg_replace_callback('/(联系人|收件人|法人姓名|姓名)\s*[:：]?\s*([\x{4e00}-\x{9fa5}·]{2,4})/u', function ($m) use ($stop) {
            if (in_array($m[2], $stop, true)) return $m[0];
            return $m[1] . '：[联系人已脱敏]';
        }, $t);
        if ($withAddress) {
            $t = (string)preg_replace(self::RE_ADDR_LABEL, '[地址已脱敏]', $t);
            $t = (string)preg_replace(self::RE_ADDR_LABEL2, '[地址已脱敏]', $t);
            $t = (string)preg_replace(self::RE_ADDR_ROAD, '[地址已脱敏]', $t);
            $t = (string)preg_replace(self::RE_ADDR_ROAD2, '[地址已脱敏]', $t);
        }
        return $t;
    }

    /** 是否包含详细地址特征（市+区/县+路/街/号 或 路/街+号） */
    public static function hasAddressLike(string $text): bool
    {
        if ($text === '') return false;
        // 先剥离脱敏占位（避免「[地址已脱敏]」被再次识别为地址）
        $t = (string)preg_replace('/\[[^\]]{0,16}(?:已脱敏|已省略)\]/u', '', $text);
        $t = (string)preg_replace('/联系方式已脱敏/u', '', $t);
        if ($t === '') return false;
        if (preg_match(self::RE_ADDR_LABEL, $t)) return true;
        if (preg_match(self::RE_ADDR_LABEL2, $t)) return true;
        if (preg_match(self::RE_ADDR_ROAD, $t)) return true;
        if (preg_match(self::RE_ADDR_ROAD2, $t)) return true;
        return false;
    }

    /** 是否包含联系方式（手机号/电话/URL/邮箱/微信/QQ/长数字） */
    public static function hasContactInfo(string $text): bool
    {
        if ($text === '') return false;
        if (preg_match(self::RE_PHONE, $text)) return true;
        if (preg_match(self::RE_URL, $text)) return true;
        if (preg_match(self::RE_EMAIL, $text)) return true;
        if (preg_match(self::RE_WECHAT, $text)) return true;
        if (preg_match(self::RE_QQ, $text)) return true;
        if (preg_match(self::RE_CONTACT_LABEL, $text)) return true;
        if (preg_match('/\d{8,}/', $text)) return true;
        return false;
    }

    /** 去除联系方式后的候选店名（用于 suggestion；不做地址脱敏） */
    public static function stripContact(string $text): string
    {
        if ($text === '') return '';
        $t = $text;
        $t = (string)preg_replace(self::RE_URL, '', $t);
        $t = (string)preg_replace(self::RE_EMAIL, '', $t);
        $t = (string)preg_replace(self::RE_WECHAT, '', $t);
        $t = (string)preg_replace(self::RE_QQ, '', $t);
        $t = (string)preg_replace(self::RE_CONTACT_LABEL, '', $t);
        $t = (string)preg_replace(self::RE_PHONE, '', $t);
        $t = (string)preg_replace('/\d{8,}/', '', $t);
        // 清理残留标点/分隔符
        $t = (string)preg_replace('/[（(【\[【]?\s*(?:电话|手机|微信|联系|QQ|qq)\s*[）)】\]]?/u', '', $t);
        $t = (string)preg_replace('#^[\s\-_·:：,，、/|]+|[\s\-_·:：,，、/|]+$#u', '', $t);
        $t = (string)preg_replace('/\s+/u', '', $t);
        return trim($t);
    }

    /**
     * 扫描 PII。
     * @param bool $withAddress 是否把详细地址也算敏感（日志/notes 用 true；店名/通用文本用 false）
     * @return string[]
     */
    public static function scanPii(string $text, bool $withAddress = false): array
    {
        $hits = [];
        if (preg_match(self::RE_PHONE, $text)) $hits[] = 'phone';
        if (preg_match(self::RE_IDCARD, $text)) $hits[] = 'id_card';
        if (preg_match(self::RE_TAX, $text)) $hits[] = 'tax_no';
        if (preg_match(self::RE_BANK, $text)) $hits[] = 'bank_card';
        if (preg_match(self::RE_URL, $text)) $hits[] = 'url';
        if (preg_match(self::RE_EMAIL, $text)) $hits[] = 'email';
        if (preg_match(self::RE_WECHAT, $text)) $hits[] = 'wechat';
        if (preg_match(self::RE_QQ, $text)) $hits[] = 'qq';
        if (preg_match(self::RE_CONTACT_LABEL, $text)) $hits[] = 'contact';
        if (preg_match(self::RE_UID, $text)) $hits[] = 'uid';
        if ($withAddress && self::hasAddressLike($text)) $hits[] = 'address';
        return array_values(array_unique($hits));
    }

    /** 递归脱敏（日志/响应兜底） */
    public static function redactDeep($value, bool $withAddress = true)
    {
        if (is_string($value)) return self::redactText($value, $withAddress);
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) $out[$k] = self::redactDeep($v, $withAddress);
            return $out;
        }
        return $value;
    }

    /**
     * 入参白名单（join-guide / join-fix 不接收任何图片/文件字段；多余字段直接丢弃）。
     * 返回键：category_hint / store_name / company_name / service_times / notes（均已脱敏；store_name/company_name 同时保留 raw 由 Service 处理）。
     * 说明（2026-12-15 老板口径）：店铺名称可与公司名称不同；company_name 用于「店名含公司/厂/商行且与执照公司名不同」黄提示，仅可选项。
     */
    public static function sanitizeInput($raw): array
    {
        $in = is_array($raw) ? $raw : [];
        $hintRaw = self::cleanRaw($in['category_hint'] ?? '', 100);
        $nameRaw = self::cleanRaw($in['store_name'] ?? '', 60);
        $companyRaw = self::cleanRaw($in['company_name'] ?? '', 80);
        $svcRaw = $in['service_times'] ?? '';
        if (is_array($svcRaw)) {
            $parts = [];
            foreach (array_slice($svcRaw, 0, 5) as $p) {
                $p = self::cleanRaw($p, 40);
                if ($p !== '') $parts[] = $p;
            }
            $svcRaw = implode(' ', $parts);
        } else {
            $svcRaw = self::cleanRaw($svcRaw, 80);
        }
        $notesRaw = self::cleanRaw($in['notes'] ?? '', 300);
        $notes = self::redactText($notesRaw, true);
        // 地址兜底：脱敏后仍疑似含详细地址 → 丢弃 notes（规则仍用 category_hint 原文）
        if ($notes !== '' && self::hasAddressLike($notes)) $notes = '';
        return [
            'category_hint' => self::redactText($hintRaw, false),
            'store_name' => self::redactText($nameRaw, false),
            'company_name' => self::redactText($companyRaw, false),
            'service_times' => self::redactText($svcRaw, false),
            'notes' => $notes,
            '_raw' => [
                'category_hint' => $hintRaw,
                'store_name' => $nameRaw,
                'company_name' => $companyRaw,
                'service_times' => $svcRaw,
                'notes' => $notesRaw,
            ],
        ];
    }

    /** 去掉内部 _raw 字段（模型 payload / 日志用） */
    public static function publicInput(array $sanitized): array
    {
        $out = [];
        foreach (['category_hint', 'store_name', 'company_name', 'service_times', 'notes'] as $k) {
            $out[$k] = (string)($sanitized[$k] ?? '');
        }
        return $out;
    }
}
