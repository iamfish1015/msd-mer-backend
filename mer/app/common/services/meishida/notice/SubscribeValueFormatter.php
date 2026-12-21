<?php
// +----------------------------------------------------------------------
// | 每食达二开：订阅消息字段值格式化（1.0.269 · 订阅消息真打通）
// | 微信订阅消息按关键词类型有格式/长度硬约束（thing≤20、phrase≤5、amount≤10、
// | character_string≤32、time≤20；time 官方示例为「2019年10月1日 15:01」）。
// | 本类统一处理：类型长度截断、时间/日期/金额格式化，避免 47003 argument invalid。
// | 纯函数、无 DB 依赖，单测可独立覆盖。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

class SubscribeValueFormatter
{
    /** 订阅消息关键词长度上限（与 SubscribeNotifyService::LENGTH_LIMIT 一致） */
    const LENGTH_LIMIT = [
        'thing' => 20,
        'phrase' => 5,
        'character_string' => 32,
        'amount' => 10,
        'name' => 10,
        'number' => 32,
        'date' => 20,
        'time' => 20,
    ];

    /** 槽位类型：thing1 → thing */
    public static function slotType(string $slot): string
    {
        return (string)preg_replace('/\d+$/', '', $slot);
    }

    public static function limit(string $slot): int
    {
        return self::LENGTH_LIMIT[self::slotType($slot)] ?? 32;
    }

    /**
     * 规范化并截断一个槽位值（空值返回空串，由调用方决定跳过/兜底）。
     */
    public static function normalize(string $slot, string $value): string
    {
        $v = trim(strip_tags((string)$value));
        if ($v === '') return '';
        $type = self::slotType($slot);
        if ($type === 'time') {
            $v = self::formatTime($v);
        } elseif ($type === 'date') {
            $v = self::formatDate($v);
        } elseif ($type === 'amount') {
            $v = self::formatAmount($v);
        }
        return mb_substr($v, 0, self::limit($slot));
    }

    /**
     * time 关键词：统一输出微信文档示例格式（Y年n月j日 H:i，≤20 字符）。
     * 入参兼容：Y-m-d H:i:s / Y-m-d H:i / 时间戳（秒/毫秒）/ 已是中文格式。
     */
    public static function formatTime(string $value): string
    {
        $v = trim($value);
        if ($v === '') return '';
        if (preg_match('/^\d{1,2}:\d{2}$/', $v)) return $v;
        if (preg_match('/^\d{10,13}$/', $v)) {
            $ts = strlen($v) >= 13 ? (int)floor((int)$v / 1000) : (int)$v;
            return date('Y年n月j日 H:i', $ts);
        }
        // 已是「Y年n月j日 H:i」或「Y年n月j日」→ 规范化补零/去秒
        $ts = strtotime(str_replace(['年', '月', '日'], ['-', '-', ''], $v));
        if ($ts === false) return mb_substr($v, 0, 20);
        return date('Y年n月j日 H:i', $ts);
    }

    /** date 关键词：Y年n月j日 */
    public static function formatDate(string $value): string
    {
        $v = trim($value);
        if ($v === '') return '';
        if (preg_match('/^\d{10,13}$/', $v)) {
            $ts = strlen($v) >= 13 ? (int)floor((int)$v / 1000) : (int)$v;
            return date('Y年n月j日', $ts);
        }
        $ts = strtotime(str_replace(['年', '月', '日'], ['-', '-', ''], $v));
        if ($ts === false) return mb_substr($v, 0, 20);
        return date('Y年n月j日', $ts);
    }

    /** amount 关键词：两位小数（258 → 258.00）；非数字原样截断 */
    public static function formatAmount(string $value): string
    {
        $v = trim($value);
        if ($v === '') return '';
        $clean = str_replace([',', '¥', '￥', ' '], '', $v);
        if (preg_match('/^-?\d+(\.\d+)?$/', $clean)) {
            return number_format((float)$clean, 2, '.', '');
        }
        return mb_substr($v, 0, 10);
    }
}
