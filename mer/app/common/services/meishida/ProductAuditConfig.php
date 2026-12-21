<?php
// +----------------------------------------------------------------------
// | 每食达：商户商品是否需要平台审核 开关（1.0.271）
// | 配置键 msd_product_audit_enabled（eb_system_config_value, mer_id=0）
// |   缺省/异常 => 需审核（保持现状）；
// |   仅明确配置为 0 => 免审核：商户提交商品自动通过并上架（内容变更也不再复审/下架）。
// | 读取直连 DB（不走缓存），切换即时生效。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class ProductAuditConfig
{
    const KEY = 'msd_product_audit_enabled';

    /** 是否需要平台审核（默认 true；仅显式 0 才免审） */
    public static function required(): bool
    {
        try {
            $v = Db::name('system_config_value')->where('config_key', self::KEY)->where('mer_id', 0)->value('value');
            if ($v === null || $v === '') { return true; }
            return !((string)$v === '0' || strtolower((string)$v) === 'false');
        } catch (\Throwable $e) {
            Log::warning('ProductAuditConfig read fail: ' . $e->getMessage());
            return true;
        }
    }

    /** 写入开关：true=需审核（1） false=免审核（0） */
    public static function set(bool $required): bool
    {
        $val = $required ? '1' : '0';
        $exists = Db::name('system_config_value')->where('config_key', self::KEY)->where('mer_id', 0)->find();
        if ($exists) {
            Db::name('system_config_value')->where('config_key', self::KEY)->where('mer_id', 0)->update(['value' => $val]);
        } else {
            Db::name('system_config_value')->insert([
                'config_key' => self::KEY, 'value' => $val, 'mer_id' => 0, 'create_time' => date('Y-m-d H:i:s'),
            ]);
        }
        return $required;
    }
}
