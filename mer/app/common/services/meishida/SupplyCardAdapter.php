<?php
// +----------------------------------------------------------------------
// | 每食达 P1-8：供应大厅统一卡片适配层（决策 #6-C 短期双源统一卡片）
// | 目的：供应表（meishida_market_supply）与商品库（store_product）两套口径
// |       映射为同一张卡片结构，C 端列表只吐一种卡片，杜绝「同货两价」。
// | 口径：
// |   * 只读、不写库、不涉及 cost（D-006 全站零 cost 下发）；
// |   * 联系方式/精确坐标绝不下发（D-004）：只下发城市与「计算后的距离」；
// |   * 供应源字段保留 supply 原始字段（supply_qty/unit/moq/base_price/
// |     price_tiers/ship_from/cold_chain/invoice_type/is_framework/sample_flag/
// |     valid_until），历史调用方（求购大厅「大宗批发」Tab）零改动兼容。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class SupplyCardAdapter
{
    /** 温区规范值（与供应发布页 COLDS 口径一致，见 supply-publish.js） */
    const COLD_CHAIN = ['冷冻 -18℃', '冷藏 0-4℃', '常温'];

    /** 发票口径 */
    const INVOICE = [0 => '不限', 1 => '普票', 2 => '专票'];

    /** 商家认证等级（eb_meishida_merchant_cert.apply_level，A2） */
    const CERT_LEVELS = [1 => '主体认证', 2 => '食品资质', 3 => '冷链认证', 4 => '实地认证'];

    /** 供应源 → 统一卡片 */
    public static function fromSupply(array $row, array $ctx = []): array
    {
        $supplyId = (int)($row['supply_id'] ?? 0);
        $basePrice = round((float)($row['base_price'] ?? 0), 2);
        $moq = (float)($row['moq'] ?? 0);
        $unit = (string)($row['unit'] ?? '');
        $qty = (float)($row['supply_qty'] ?? 0);
        $tiers = self::tiers($row['price_tiers'] ?? $row['price_tiers_json'] ?? null);
        $images = self::jsonList($row['images'] ?? null);
        $image = $images ? (string)$images[0] : '';
        $cold = trim((string)($row['cold_chain'] ?? ''));
        $invoice = (int)($row['invoice_type'] ?? 0);
        $certLevel = (int)($row['cert_level'] ?? 0);
        $company = trim((string)($row['company'] ?? ''));
        $shipFrom = trim((string)($row['ship_from'] ?? ''));
        $updateTime = (int)($row['update_time'] ?? 0);
        $updateText = $updateTime > 0 ? self::timeAgo($updateTime) : '';

        // 距离：仅当买家定位 + 供应商关联商户有坐标时计算；坐标用完即弃，绝不下发
        $distance = null;
        $distanceText = '';
        $lat = self::numOrNull($row['lat'] ?? null);
        $lng = self::numOrNull($row['long'] ?? null);
        if (isset($ctx['lat'], $ctx['lng']) && $ctx['lat'] !== null && $ctx['lng'] !== null && $lat !== null && $lng !== null) {
            $distance = round(self::distanceKm((float)$ctx['lat'], (float)$ctx['lng'], $lat, $lng), 1);
            $distanceText = self::distanceText($distance);
        }

        $tier = $tiers ? $tiers[0] : null;
        // 供应为「基础价 + 阶梯价」模型，与商品库「我的价」模型不同：
        // 统一卡片只给「起价 + 阶梯提示」，不做客户类型价计算（供应表无该口径）。
        $priceText = $basePrice > 0 ? '¥' . self::money($basePrice) . ' 起' : '询价';

        return [
            'source' => 'supply',
            'kind' => 'supply',
            'id' => $supplyId,
            'product_id' => 'S' . $supplyId,
            // ---- 供应原始字段（历史调用方兼容，勿删） ----
            'supply_id' => $supplyId,
            'title' => (string)($row['title'] ?? ''),
            'market_path' => (string)($row['market_path'] ?? ''),
            'category_id' => (int)($row['category_id'] ?? 0),
            'variety_id' => (int)($row['variety_id'] ?? 0),
            'breed_id' => (int)($row['breed_id'] ?? 0),
            'spec' => (string)($row['spec'] ?? ''),
            'supply_qty' => $qty,
            'unit' => $unit,
            'moq' => $moq,
            'base_price' => $basePrice,
            'price_tiers' => $tiers,
            'origin' => (string)($row['origin'] ?? ''),
            'ship_from' => $shipFrom,
            'cold_chain' => $cold,
            'invoice_type' => $invoice,
            'delivery_days' => (int)($row['delivery_days'] ?? 0),
            'sample_flag' => (int)($row['sample_flag'] ?? 0),
            'is_framework' => (int)($row['is_framework'] ?? 0),
            'valid_until' => (string)($row['valid_until'] ?? ''),
            'status' => (int)($row['status'] ?? 0),
            'view_count' => (int)($row['view_count'] ?? 0),
            'quote_count' => (int)($row['quote_count'] ?? 0),
            'create_time' => (int)($row['create_time'] ?? 0),
            'update_time' => $updateTime,
            // ---- 统一卡片字段 ----
            'name' => (string)($row['title'] ?? ''),
            'spec_text' => (string)($row['spec'] ?? ''),
            'image' => $image,
            'images' => $images,
            'price' => $basePrice,
            'price_text' => $priceText,
            'price_label' => $basePrice > 0 ? '起价' : '询价',
            'tier_qty' => $tier ? (float)($tier['min_qty'] ?? 0) : 0.0,
            'tier_price' => $tier ? (float)($tier['unit_price'] ?? 0) : 0.0,
            'moq_text' => $moq > 0 ? '起订 ' . self::qty($moq) . $unit : '一件起批',
            'unit_text' => $unit,
            'stock' => $qty,
            'cold_chain_text' => $cold,
            'invoice_text' => self::INVOICE[$invoice] ?? '不限',
            'is_framework' => (int)($row['is_framework'] ?? 0),
            'sample_text' => (int)($row['sample_flag'] ?? 0) ? '可看样' : '',
            'delivery_days' => (int)($row['delivery_days'] ?? 0),
            'cert_level' => $certLevel,
            'cert_text' => self::CERT_LEVELS[$certLevel] ?? '',
            'update_text' => $updateText,
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'merchant' => [
                'mer_id' => (int)($row['mer_id'] ?? 0),
                'mer_name' => $company,
                'company' => $company,
                'supplier_id' => (int)($row['supplier_id'] ?? 0),
                'supplier_type' => (int)($row['supplier_type'] ?? 0),
            ],
            'supplier_name' => $company,
            'distance' => $distance,
            'distance_text' => $distanceText,
            'detail_url' => '/pages/meishida-publish/supply-detail?id=' . $supplyId,
        ];
    }

    /**
     * 商品库行 → 统一卡片（H3-07 双源合并预留；本轮不接线，只保证字段口径一致）
     * 说明：商品库卡片的价格由既有 applyListPrices 逻辑算「我的价」，此处不重算。
     */
    public static function fromProduct(array $row, array $ctx = []): array
    {
        $productId = (int)($row['product_id'] ?? 0);
        $merchant = is_array($row['merchant'] ?? null) ? $row['merchant'] : [];
        $image = (string)($row['image'] ?? '');
        $distance = isset($ctx['distance']) && is_numeric($ctx['distance']) ? (float)$ctx['distance'] : null;
        return [
            'source' => 'product',
            'kind' => 'goods',
            'id' => $productId,
            'product_id' => $productId,
            'title' => (string)($row['store_name'] ?? ''),
            'name' => (string)($row['store_name'] ?? ''),
            'spec_text' => '',
            'market_path' => '',
            'image' => $image,
            'images' => $image !== '' ? [$image] : [],
            'price' => round((float)($row['price'] ?? 0), 2),
            'price_text' => '',
            'price_label' => '',
            'moq' => 0.0,
            'moq_text' => '',
            'unit' => (string)($row['unit_name'] ?? ''),
            'unit_text' => (string)($row['unit_name'] ?? ''),
            'stock' => (float)($row['stock'] ?? 0),
            'cold_chain' => '',
            'cold_chain_text' => '',
            'invoice_text' => '',
            'is_framework' => 0,
            'cert_level' => 0,
            'cert_text' => '',
            'update_text' => '',
            'mer_id' => (int)($merchant['mer_id'] ?? ($row['mer_id'] ?? 0)),
            'merchant' => [
                'mer_id' => (int)($merchant['mer_id'] ?? ($row['mer_id'] ?? 0)),
                'mer_name' => (string)($merchant['mer_name'] ?? ($row['mer_name'] ?? '')),
            ],
            'supplier_name' => (string)($merchant['mer_name'] ?? ($row['mer_name'] ?? '')),
            'distance' => $distance,
            'distance_text' => $distance === null ? '' : self::distanceText($distance),
            'detail_url' => '/pages/meishida-goods/detail?id=' . $productId,
        ];
    }

    /** 两点球面距离（km，haversine） */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $a = min(1.0, max(0.0, $a));
        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public static function distanceText(float $km): string
    {
        if ($km <= 0) return '0m';
        if ($km < 1) return max(1, (int)round($km * 1000)) . 'm';
        return round($km, 1) . 'km';
    }

    public static function timeAgo(int $timestamp): string
    {
        $diff = time() - $timestamp;
        if ($diff < 60) return '刚刚更新';
        if ($diff < 3600) return (int)floor($diff / 60) . '分钟前更新';
        if ($diff < 86400) return (int)floor($diff / 3600) . '小时前更新';
        if ($diff < 30 * 86400) return (int)floor($diff / 86400) . '天前更新';
        return date('m-d', $timestamp) . '更新';
    }

    /** 温区文本规范化（兼容历史脏值：如「冷冻」「冷冻 -18℃」） */
    public static function normalizeColdChain(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        if (mb_strpos($value, '冷冻') !== false) return self::COLD_CHAIN[0];
        if (mb_strpos($value, '冷藏') !== false) return self::COLD_CHAIN[1];
        if (mb_strpos($value, '常温') !== false) return self::COLD_CHAIN[2];
        return $value;
    }

    private static function tiers($raw): array
    {
        if (is_string($raw)) $raw = json_decode($raw, true) ?: [];
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $tier) {
            if (!is_array($tier)) continue;
            $out[] = [
                'min_qty' => (float)($tier['min_qty'] ?? 0),
                'max_qty' => (float)($tier['max_qty'] ?? 0),
                'unit_price' => (float)($tier['unit_price'] ?? 0),
            ];
        }
        return $out;
    }

    private static function jsonList($raw): array
    {
        if (is_string($raw)) $raw = json_decode($raw, true) ?: [];
        if (!is_array($raw)) return [];
        return array_values(array_filter(array_map('strval', $raw), function ($v) {
            return trim($v) !== '';
        }));
    }

    private static function numOrNull($value): ?float
    {
        if ($value === null || $value === '') return null;
        if (!is_numeric($value)) return null;
        return (float)$value;
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private static function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
