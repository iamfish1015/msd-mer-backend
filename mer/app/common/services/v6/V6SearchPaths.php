<?php
// +----------------------------------------------------------------------
// | 每食达 C2 · 全局搜索 · 落地路径（平台端 + 商户端）
// +----------------------------------------------------------------------
// | 为什么不改 V5.16 的 SearchFormatter::PATHS：
// |   SearchFormatter 同时服务**老后台** `/sys/meishida/search`，直接改 PATHS 会把老后台
// |   的点击跳转也换掉（老后台没有 /platform/* 路由）。所以 V6 BFF 在服务层覆盖 path 字段，
// |   老接口行为零变化，回滚只需撤掉新文件。
// |
// | 路径规则以**当前真实路由**为准（2026-12-19 核对 _build_v5/src/router/*.routes.ts）：
// |   · 订单详情   /order/detail/:id?        -> 用路径参数（前端 OrderDetail 读 params.id）
// |   · 商品       /product/list?product_id= （平台暂无商品详情页）
// |   · 商户       /merchant/list?mer_id=    （平台暂无商户详情页）
// |   · 买家认证   /merchant/buyer-auth?uid=
// |   · 入驻申请   /merchant/apply?apply_id= （两期只有入驻审核列表，没有 detail 子路由）
// |   · 商户端     /order/list /product/list /customers（无订单详情页，先落列表带参）
// | 前端再做一次前缀归一（api/search.ts: normalizeSearchPath），生产 URL 简化包也能跳对。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6SearchPaths
{
    private const TEMPLATES = [
        'platform' => [
            'orders'    => '/platform/order/detail/%s',
            'products'  => '/platform/product/list?product_id=%s',
            'merchants' => '/platform/merchant/list?mer_id=%s',
            'buyers'    => '/platform/merchant/buyer-auth?uid=%s',
            'applies'   => '/platform/merchant/apply?apply_id=%s',
        ],
        'merchant' => [
            'orders'    => '/shop/order/list?order_id=%s',
            'products'  => '/shop/product/list?product_id=%s',
            'customers' => '/shop/customers?uid=%s',
        ],
    ];

    /** 生成落地路径；未知类型返回空串（前端会拒绝跳转，不产生死链） */
    public static function of(string $side, string $type, $key): string
    {
        $tpl = self::TEMPLATES[$side][$type] ?? '';
        if ($tpl === '') return '';
        return sprintf($tpl, rawurlencode((string)$key));
    }
}
