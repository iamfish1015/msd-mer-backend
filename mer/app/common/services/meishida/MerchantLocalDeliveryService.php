<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户「同城配送履约能力」判定 + 配送方式默认值/中文名
// +----------------------------------------------------------------------
// | 老板 2026-12-20 拍板（配送方式 1+2+3）：
// |   · 新建商品默认按商户类型定：有同城履约能力 → [到店自提, 同城配送]；否则 → [到店自提, 快递]；
// |     **不是全选 3 种**，也**不是**「谁都能开同城」。
// |   · 历史补齐只能对「确实有同城履约能力」的商户做（判据见 evidence()）。
// |
// | 为什么需要一个独立服务：判据要同时被
// |   ① 商户端 POST /m6/api/product/create（默认值）
// |   ② 商户端 GET  /m6/api/product/category/tree（发布页勾选默认值）
// |   ③ 商户端 GET  /m6/api/product/detail/:id（回显兜底默认值）
// |   ④ 平台端 /sys/meishida/product/manage/schema（平台代录默认值）
// |   ⑤ sql/ 历史补齐脚本（名单口径，脚本内联同一套 SQL）
// | 复用，任何一处各写一遍都会漂移 → 全站唯一真源。
// |
// | 判据（2026-12-20 lead 口径，四条任一成立 + 商户有效）：
// |   S1 eb_meishida_self_delivery_config 有该商户的启用配置（status=1）
// |   S2 eb_delivery_station 有归属该商户、支持同城（switch_city=1）、启用且未删除的配送站
// |   S3 eb_meishida_ops_staff 有该商户的、已审批通过的配送员（staff_type=courier, audit_status=approved, status=1）
// |   S4 eb_meishida_merchant_staff 有该商户的「配送角色」员工（role_key ∈ COURIER_ROLE_KEYS）
// | 前置：eb_merchant 存在且 is_del=0 且 status=1（已删除/已停用商户一律不判为"有履约能力"）。
// |
// | 口径边界（写死在代码里，避免以后被人"顺手"放宽）：
// |   · **不看** eb_merchant.delivery_way（那是商户自己声明的配送方式，不是履约能力证据）；
// |   · **不看** 商品历史值（历史商品有没有同城，不能证明现在送得了）；
// |   · 无缓存穿透：同请求内按 mer_id 记忆，跨请求不缓存（配置随时可能被平台改）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class MerchantLocalDeliveryService
{
    const WAY_SELF_PICKUP = 1;
    const WAY_EXPRESS     = 2;
    const WAY_LOCAL       = 3;

    /** 有同城履约能力 → 默认 [到店自提, 同城配送]（老板口径：不是全选 3 种） */
    const DEFAULT_WITH_LOCAL = [self::WAY_SELF_PICKUP, self::WAY_LOCAL];
    /** 无同城履约能力 → 默认 [到店自提, 快递] */
    const DEFAULT_WITHOUT_LOCAL = [self::WAY_SELF_PICKUP, self::WAY_EXPRESS];

    /** 配送方式中文名（审核台/前端提示共用，与 V6MerchantProductPublishService::normalizeDeliveryWay 的枚举同序） */
    const WAY_TEXT = [
        self::WAY_SELF_PICKUP => '到店自提',
        self::WAY_EXPRESS     => '快递',
        self::WAY_LOCAL       => '同城配送',
    ];

    /** 商家员工表里视为「配送角色」的 role_key（历史/拟用写法都收，大小写不敏感） */
    const COURIER_ROLE_KEYS = ['delivery', 'courier', 'rider', 'driver', 'peisong', 'express', '配送', '配送员'];

    /** @var array<int,array> 同请求内记忆（键 = mer_id） */
    private static $cache = [];

    // ==================================================================
    // 判据
    // ==================================================================

    /** 该商户是否有「同城配送履约能力」（历史补齐 / 新建默认值的唯一开关） */
    public static function hasLocalCapability(int $merId): bool
    {
        $ev = self::evidence($merId);
        return (int)($ev['has'] ?? 0) === 1;
    }

    /**
     * 判据明细（给默认值、历史补齐名单、交付文档共用；可解释、可复现）。
     *
     * @return array{
     *   mer_id:int, has:int, merchant_alive:int,
     *   signals:string[], evidence:array<string,int|string>,
     *   default_ways:int[], default_way_text:string
     * }
     */
    public static function evidence(int $merId): array
    {
        if ($merId <= 0) {
            return self::result(0, 0, []);
        }
        if (isset(self::$cache[$merId])) {
            return self::$cache[$merId];
        }

        $detail = [
            'merchant_alive'       => 0,
            'self_delivery_config' => 0,
            'delivery_station'     => 0,
            'ops_staff_courier'    => 0,
            'merchant_staff_role'  => 0,
        ];
        $signals = [];

        // 0) 商户有效性：已删除/已停用商户不判为"有履约能力"
        try {
            $merchant = Db::name('merchant')->where('mer_id', $merId)
                ->field('mer_id,is_del,status')->find();
        } catch (\Throwable $e) {
            $merchant = null;
            Log::warning('MerchantLocalDeliveryService merchant query fail mer_id=' . $merId . ' ' . $e->getMessage());
        }
        if (!$merchant || (int)$merchant['is_del'] === 1 || (int)$merchant['status'] !== 1) {
            $detail['merchant_alive'] = 0;
            return self::$cache[$merId] = self::result($merId, 0, $detail, []);
        }
        $detail['merchant_alive'] = 1;

        // S1 同城自配送配置
        try {
            $n = (int)Db::name('meishida_self_delivery_config')
                ->where('mer_id', $merId)->where('status', 1)->count();
            if ($n > 0) {
                $detail['self_delivery_config'] = $n;
                $signals[] = 'self_delivery_config';
            }
        } catch (\Throwable $e) {
            Log::warning('MerchantLocalDeliveryService self_delivery_config fail mer_id=' . $merId . ' ' . $e->getMessage());
        }

        // S2 同城配送站（归属该商户 + 支持同城 + 启用 + 未删）
        try {
            $n = (int)Db::name('delivery_station')
                ->where('mer_id', $merId)->where('switch_city', 1)
                ->where('status', 1)->where('is_del', 0)->count();
            if ($n > 0) {
                $detail['delivery_station'] = $n;
                $signals[] = 'delivery_station';
            }
        } catch (\Throwable $e) {
            Log::warning('MerchantLocalDeliveryService delivery_station fail mer_id=' . $merId . ' ' . $e->getMessage());
        }

        // S3 配送员（已审批通过的 courier）
        try {
            $n = (int)Db::name('meishida_ops_staff')
                ->where('mer_id', $merId)->where('staff_type', 'courier')
                ->where('audit_status', 'approved')->where('status', 1)->where('is_del', 0)->count();
            if ($n > 0) {
                $detail['ops_staff_courier'] = $n;
                $signals[] = 'ops_staff_courier';
            }
        } catch (\Throwable $e) {
            Log::warning('MerchantLocalDeliveryService ops_staff fail mer_id=' . $merId . ' ' . $e->getMessage());
        }

        // S4 商家员工「配送角色」（role_key 大小写 / 中英文写法不统一 → 取出来在 PHP 侧大小写不敏感比对）
        try {
            $keys = array_map(static fn($k) => mb_strtolower((string)$k), self::COURIER_ROLE_KEYS);
            $roleKeys = Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('is_del', 0)->column('role_key');
            $hit = 0;
            foreach ((array)$roleKeys as $rk) {
                if (in_array(mb_strtolower(trim((string)$rk)), $keys, true)) $hit++;
            }
            if ($hit > 0) {
                $detail['merchant_staff_role'] = $hit;
                $signals[] = 'merchant_staff_role';
            }
        } catch (\Throwable $e) {
            Log::warning('MerchantLocalDeliveryService merchant_staff fail mer_id=' . $merId . ' ' . $e->getMessage());
        }

        $detail['signals'] = implode(',', $signals);
        return self::$cache[$merId] = self::result($merId, $signals ? 1 : 0, $detail, $signals);
    }

    // ==================================================================
    // 默认值 / 展示
    // ==================================================================

    /**
     * 新建商品配送方式默认值（int[]，升序，至少含 1=到店自提）。
     * 有同城履约能力 → [1,3]；否则 → [1,2]。
     */
    public static function defaultWays(int $merId): array
    {
        return self::hasLocalCapability($merId) ? self::DEFAULT_WITH_LOCAL : self::DEFAULT_WITHOUT_LOCAL;
    }

    /** 默认值的逗号串形式（直接写 eb_store_product.delivery_way） */
    public static function defaultWayString(int $merId): string
    {
        return implode(',', self::defaultWays($merId));
    }

    /** 配送方式下拉/勾选项（与前端 DELIVERY_OPTIONS 同序） */
    public static function options(): array
    {
        $out = [];
        foreach (self::WAY_TEXT as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label, 'text' => $label];
        }
        return $out;
    }

    /**
     * 配送方式中文名：'1,3' → '到店自提、同城配送'；未知值原样保留（不编造）。
     * 只用于展示（审核台并排 diff / 前端提示），不参与任何写入判断。
     */
    public static function text($raw): string
    {
        if ($raw === null) {
            return '';
        }
        $list = is_array($raw) ? $raw : explode(',', (string)$raw);
        $out = [];
        foreach ($list as $one) {
            if (is_array($one)) $one = $one['value'] ?? $one['code'] ?? '';
            $s = trim((string)$one);
            if ($s === '') continue;
            $n = (int)$s;
            $out[] = self::WAY_TEXT[$n] ?? $s;
        }
        return implode('、', array_values(array_unique($out)));
    }

    /** 清空同请求记忆（演练/长驻进程里改库后重新判定用；生产请求内不需要调） */
    public static function flush(): void
    {
        self::$cache = [];
    }

    // ==================================================================

    private static function result(int $merId, int $has, array $detail, array $signals = []): array
    {
        $ways = $has === 1 ? self::DEFAULT_WITH_LOCAL : self::DEFAULT_WITHOUT_LOCAL;
        return [
            'mer_id'           => $merId,
            'has'              => $has,
            'merchant_alive'   => (int)($detail['merchant_alive'] ?? 0),
            'signals'          => $signals,
            'evidence'         => $detail,
            'default_ways'     => $ways,
            'default_way_text' => self::text(implode(',', $ways)),
        ];
    }
}
