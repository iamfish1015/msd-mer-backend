<?php
// +----------------------------------------------------------------------
// | 每食达 C2 · 平台端全局搜索 · 类型 ↔ 权限码 / 文案映射（唯一真源）
// +----------------------------------------------------------------------
// | 为什么单独一份：路由里**不能**写单一 `_perm`（只有订单权限的人会被整条接口 403）；
// | 判权只能在服务里按类型逐个 can()。这份映射同时被「服务端裁剪」与「denied 文案」使用，
// | 避免两处口径漂移（前端 constants/perms.ts 是展示用的另一份，码值以本文件为准）。
// |
// | 口径来源：globalsearch/02-索引方案.md §9 权限矩阵。
// | 注意：02 文档里写的 `order.customer.view` / `product.view` 在 V6 码表
// | （V6PlatformPermService::CATALOG / 前端 constants/perms.ts）里**不存在**，
// | 这里一律映射到码表里真实存在的码，避免 can() fail-closed 把所有人判成无权：
// |   · 订单字段级（买家手机）  -> order.detail.view（码表：看订单详情（含收货信息））
// |   · 商品组级                -> product.manage.view | product.audit.view（任一可见）
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6SearchPermMap
{
    /** 平台端搜索分组顺序（= 返回 data 的键顺序，也是契约 §5.2 的固定顺序） */
    public const TYPES = ['orders', 'products', 'merchants', 'buyers', 'applies'];

    /** 组级权限码（任一命中即可见该组） */
    public const GROUP_CODES = [
        'orders'    => ['order.view'],
        'products'  => ['product.manage.view', 'product.audit.view'],
        'merchants' => ['merchant.list.view'],
        'buyers'    => ['merchant.buyer.auth.audit'],
        'applies'   => ['merchant.apply.view'],
    ];

    /**
     * 字段级权限码（有组级权、缺这个码 -> 条目级 locked=true）。
     * 空数组 = 该类型没有敏感字段，不做条目级裁剪。
     */
    public const DETAIL_CODES = [
        'orders'    => ['order.detail.view'],
        'products'  => [],
        'merchants' => ['merchant.detail.view'],
        'buyers'    => [],
        'applies'   => ['merchant.apply.audit'],
    ];

    /** 组级无权限文案（meta.denied[].reason；不出现权限码原文） */
    public const DENY_REASON = [
        'orders'    => '无「订单」查看权限',
        'products'  => '无「商品库」查看权限',
        'merchants' => '无「商户列表」查看权限',
        'buyers'    => '无「买家认证审核」权限',
        'applies'   => '无「入驻申请」查看权限',
    ];

    /** 条目级置灰原因（locked=true 时的 lock_reason） */
    public const LOCK_REASON = [
        'orders'    => '无「订单详情」查看权限，买家信息不可见',
        'merchants' => '无「商户资料」查看权限，联系人与手机号不可见',
        'applies'   => '无「入驻审核」权限，联系方式不可见',
    ];

    /** 组中文名（进 title/subtitle 与 denied 文案） */
    public const LABEL = [
        'orders'    => '订单',
        'products'  => '商品',
        'merchants' => '商户',
        'buyers'    => '买家认证',
        'applies'   => '入驻申请',
    ];

    /** 该组任一码命中即可见 */
    public static function groupCodes(string $type): array
    {
        return self::GROUP_CODES[$type] ?? [];
    }

    /** 字段级码（无则空数组） */
    public static function detailCodes(string $type): array
    {
        return self::DETAIL_CODES[$type] ?? [];
    }

    public static function denyReason(string $type): string
    {
        return self::DENY_REASON[$type] ?? '无查看权限';
    }

    public static function lockReason(string $type): string
    {
        return self::LOCK_REASON[$type] ?? '这条需要权限，请联系管理员开通';
    }
}
