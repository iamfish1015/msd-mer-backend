<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 灰度/维护开关（回滚开关 = 这张表，0 DDL）
// +----------------------------------------------------------------------
// | 真源：eb_meishida_v5_flag（name/value/updated_at）
// |   v6_admin_enabled    1=平台端可用；0/缺行=维护中（V6 未开）
// |   v6_merchant_enabled 1=商户端可用
// | 语义：关闭时 V6 路由统一 503 {code:'V6_MAINTENANCE'}，前端显示「V6 维护中，请使用旧版」，
// |       旧 /admin、/mer.html、/sys、/mer 全程不受影响 → 回滚 = 改开关值（不需要删文件）。
// | 纪律：读不到/异常一律按「关闭」处理（fail-closed），运维改值即生效（不走缓存，单次请求 1 条小查询）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use think\facade\Db;

class V6FlagService
{
    public const KEY_ADMIN = 'v6_admin_enabled';
    public const KEY_MERCHANT = 'v6_merchant_enabled';

    /** 开关是否开启（缺行/读失败 → false） */
    public static function enabled(string $key): bool
    {
        try {
            $v = Db::name('meishida_v5_flag')->where('name', $key)->value('value');
            return $v !== null && (string)$v === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function adminEnabled(): bool
    {
        return self::enabled(self::KEY_ADMIN);
    }

    public static function merchantEnabled(): bool
    {
        return self::enabled(self::KEY_MERCHANT);
    }
}
