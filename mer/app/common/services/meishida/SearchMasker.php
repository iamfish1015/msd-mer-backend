<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 全局搜索 · 脱敏器
// | 只做「出参前最后一道」：手机号、姓名、自由文本里的长数字串。
// | 约束：搜索接口不返回完整地址，因此本类不提供地址字段；只做兜底。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class SearchMasker
{
    /**
     * 手机号脱敏：18012342018 -> 180****2018
     * 非 11 位时按长度降级处理，绝不原样返回。
     */
    public static function maskPhone($phone): string
    {
        if ($phone === null) {
            return '';
        }
        $digits = preg_replace('/\D+/', '', (string)$phone);
        if ($digits === null || $digits === '') {
            return '';
        }
        $len = strlen($digits);
        if ($len >= 11) {
            return substr($digits, 0, 3) . '****' . substr($digits, -4);
        }
        if ($len >= 7) {
            return substr($digits, 0, 2) . '****' . substr($digits, -2);
        }
        if ($len >= 4) {
            return '****' . substr($digits, -4);
        }
        return '****';
    }

    /**
     * 姓名/联系人脱敏：张湘 -> 张*；李文杰 -> 李**；何 -> 何
     */
    public static function maskName($name): string
    {
        $name = trim((string)$name);
        if ($name === '') {
            return '';
        }
        $len = mb_strlen($name, 'UTF-8');
        if ($len <= 1) {
            return $name;
        }
        if ($len === 2) {
            return mb_substr($name, 0, 1, 'UTF-8') . '*';
        }
        return mb_substr($name, 0, 1, 'UTF-8') . str_repeat('*', min(3, $len - 1));
    }

    /**
     * 兜底：把任何 11 位连续数字串按手机号脱敏。
     * 用于 title/subtitle 拼接完成后统一过一遍（防新增字段把原文带出去）。
     */
    public static function scrub(string $text): string
    {
        $out = preg_replace('/(?<!\d)(\d{3})\d{4}(\d{4})(?!\d)/', '$1****$2', $text);
        return $out === null ? '' : $out;
    }
}
