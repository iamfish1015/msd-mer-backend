<?php
// +----------------------------------------------------------------------
// | 每食达 · 订单商品行「售卖单位 / 包装规格」快照与读取回退
// +----------------------------------------------------------------------
// | 下单：freeze() 把所选 SKU 的 unit / box_spec 冻结进 eb_store_order_product.cart_info.productAttr；
// |       之后商品改单位/包装规格，只影响新订单，不回写历史订单快照。
// | 读取：resolve()/resolveRows() 按「订单快照 → 当前 SKU → 商品级」回退；
// |       历史订单（快照无这两个键）读取时回退到当前值，不报错、不下发 null。
// | 回退口径复用 SkuUnitService（SKU 级非空优先，其次商品级；商品级 unit=eb_store_product.unit_name，
// | box_spec=eb_meishida_product_ext.box_spec）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class OrderSkuSnapshotService
{
    /**
     * 下单时调用：返回 productAttr 已带 unit / box_spec 的购物车行（不落库，由调用方随 cart_info 冻结）。
     * @param array|object $cart 下单链路的购物车行（含 product / productAttr / product_id）
     * @return array|object
     */
    public static function freeze($cart)
    {
        if (is_object($cart)) {
            $cart = method_exists($cart, 'toArray') ? $cart->toArray() : (array)$cart;
        }
        if (!is_array($cart)) {
            return $cart;
        }
        $attr = $cart['productAttr'] ?? [];
        if (is_object($attr)) {
            $attr = method_exists($attr, 'toArray') ? $attr->toArray() : (array)$attr;
        }
        if (!is_array($attr)) {
            $attr = [];
        }
        $product = $cart['product'] ?? [];
        if (is_object($product)) {
            $product = method_exists($product, 'toArray') ? $product->toArray() : (array)$product;
        }
        if (!is_array($product)) {
            $product = [];
        }
        $resolved = self::resolveRows([[
            'cart_info' => ['product' => $product, 'productAttr' => $attr],
            'product_id' => (int)($cart['product_id'] ?? ($product['product_id'] ?? ($attr['product_id'] ?? 0))),
            'product_sku' => (string)($attr['unique'] ?? ($cart['product_attr_unique'] ?? '')),
            'value_id' => (int)($attr['value_id'] ?? 0),
        ]]);
        $cart['productAttr'] = $attr;
        $cart['productAttr']['unit'] = $resolved[0]['unit'] ?? '';
        $cart['productAttr']['box_spec'] = $resolved[0]['box_spec'] ?? '';
        return $cart;
    }

    /**
     * 单行读取回退：$cartInfo 为 order_product.cart_info（已解码数组或 JSON 串）。
     * @return array{unit:string,box_spec:string}
     */
    public static function resolve($cartInfo, int $productId = 0, string $skuUnique = '', int $valueId = 0): array
    {
        $rows = self::resolveRows([[
            'cart_info' => $cartInfo,
            'product_id' => $productId,
            'product_sku' => $skuUnique,
            'value_id' => $valueId,
        ]]);
        return $rows[0] ?? ['unit' => '', 'box_spec' => ''];
    }

    /**
     * 批量读取回退（订单列表用：历史订单的当前 SKU / 商品级值批量查，避免逐行 N+1）。
     * 快照里两个值都非空的行直接返回，不查库 —— 新订单冻结后不受商品后续修改影响。
     *
     * @param array $rows 每项：cart_info（数组或 JSON 串）、product_id、product_sku、value_id（可选）
     * @return array 与入参同键序的 [['unit'=>string,'box_spec'=>string], ...]
     */
    public static function resolveRows(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $parts = [];
        $needSku = [];
        foreach ($rows as $idx => $row) {
            $ci = self::decodeCartInfo($row['cart_info'] ?? []);
            $attr = isset($ci['productAttr']) && is_array($ci['productAttr']) ? $ci['productAttr'] : [];
            $product = isset($ci['product']) && is_array($ci['product']) ? $ci['product'] : [];
            $pid = (int)($row['product_id'] ?? 0);
            if ($pid <= 0) {
                $pid = (int)($product['product_id'] ?? ($attr['product_id'] ?? 0));
            }
            $unique = trim((string)($row['product_sku'] ?? ''));
            if ($unique === '') {
                $unique = trim((string)($attr['unique'] ?? ''));
            }
            $vid = (int)($row['value_id'] ?? 0);
            if ($vid <= 0) {
                $vid = (int)($attr['value_id'] ?? 0);
            }

            // 订单快照原值（新订单）：非空即冻结值，后面不再被当前商品覆盖
            $unit = SkuUnitService::clean($attr['unit'] ?? '', SkuUnitService::UNIT_MAX);
            $box = SkuUnitService::clean($attr['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX);
            $parts[$idx] = [
                'unit' => $unit,
                'box_spec' => $box,
                'product_id' => $pid,
                'unique' => $unique,
                'value_id' => $vid,
                'product' => $product,
            ];
            if ($unit === '' || $box === '') {
                $needSku[$idx] = true;
            }
        }

        // 快照缺失/为空 → 当前 SKU（按 value_id，再按 product_id + unique）
        if ($needSku) {
            [$byValue, $byPair] = self::loadCurrentSkus($parts, $needSku);
            foreach ($needSku as $idx => $_) {
                $p = $parts[$idx];
                $sku = [];
                if ($p['value_id'] > 0 && isset($byValue[$p['value_id']])) {
                    $sku = $byValue[$p['value_id']];
                }
                if (!$sku && $p['unique'] !== '' && $p['product_id'] > 0) {
                    $sku = $byPair[$p['product_id'] . "\0" . $p['unique']] ?? [];
                }
                if ($parts[$idx]['unit'] === '') {
                    $parts[$idx]['unit'] = SkuUnitService::clean($sku['unit'] ?? '', SkuUnitService::UNIT_MAX);
                }
                if ($parts[$idx]['box_spec'] === '') {
                    $parts[$idx]['box_spec'] = SkuUnitService::clean($sku['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX);
                }
            }
        }

        // 商品级兜底：订单快照里冻结的商品级值优先；没有再查当前商品
        $needProduct = [];
        foreach ($parts as $p) {
            $pid = $p['product_id'];
            if ($pid <= 0) {
                continue;
            }
            if ($p['unit'] === '' && SkuUnitService::clean($p['product']['unit_name'] ?? '', SkuUnitService::UNIT_MAX) === '') {
                $needProduct[$pid] = true;
            }
            if ($p['box_spec'] === '' && SkuUnitService::clean($p['product']['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX) === '') {
                $needProduct[$pid] = true;
            }
        }
        [$productUnits, $productBoxes] = $needProduct ? self::loadProductDefaults(array_keys($needProduct)) : [[], []];

        $out = [];
        foreach ($parts as $idx => $p) {
            $unit = $p['unit'];
            $box = $p['box_spec'];
            if ($unit === '') {
                $unit = SkuUnitService::clean($p['product']['unit_name'] ?? '', SkuUnitService::UNIT_MAX);
                if ($unit === '' && $p['product_id'] > 0) {
                    $unit = SkuUnitService::clean($productUnits[$p['product_id']] ?? '', SkuUnitService::UNIT_MAX);
                }
            }
            if ($box === '') {
                $box = SkuUnitService::clean($p['product']['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX);
                if ($box === '' && $p['product_id'] > 0) {
                    $box = SkuUnitService::clean($productBoxes[$p['product_id']] ?? '', SkuUnitService::BOX_SPEC_MAX);
                }
            }
            $out[$idx] = ['unit' => $unit, 'box_spec' => $box];
        }
        return $out;
    }

    private static function decodeCartInfo($cartInfo): array
    {
        if (is_array($cartInfo)) {
            return $cartInfo;
        }
        if (is_object($cartInfo)) {
            if (method_exists($cartInfo, 'toArray')) {
                $cartInfo = $cartInfo->toArray();
            } elseif ($cartInfo instanceof \JsonSerializable) {
                $cartInfo = $cartInfo->jsonSerialize();
            } else {
                $cartInfo = (array)$cartInfo;
            }
            if (is_array($cartInfo)) {
                return $cartInfo;
            }
        }
        if (is_string($cartInfo) && $cartInfo !== '') {
            $decoded = json_decode($cartInfo, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * 批量取当前 SKU 的 unit / box_spec。两列未上（DDL 未执行）时返回空，由商品级兜底。
     * @return array{0:array<int,array>,1:array<string,array>} [value_id => row, "product_id\0unique" => row]
     */
    private static function loadCurrentSkus(array $parts, array $needSku): array
    {
        $byValue = [];
        $byPair = [];
        try {
            if (!SkuUnitService::available()) {
                return [$byValue, $byPair];
            }
        } catch (\Throwable $e) {
            return [$byValue, $byPair];
        }
        $valueIds = [];
        $uniquesByPid = [];
        foreach ($needSku as $idx => $_) {
            $p = $parts[$idx];
            if ($p['value_id'] > 0) {
                $valueIds[$p['value_id']] = true;
            }
            if ($p['product_id'] > 0 && $p['unique'] !== '') {
                $uniquesByPid[$p['product_id']][$p['unique']] = true;
            }
        }
        try {
            if ($valueIds) {
                $rs = Db::name('store_product_attr_value')->whereIn('value_id', array_keys($valueIds))
                    ->field('value_id,product_id,unique,unit,box_spec')->select()->toArray();
                foreach ($rs as $r) {
                    $byValue[(int)$r['value_id']] = $r;
                    $byPair[(int)$r['product_id'] . "\0" . (string)$r['unique']] = $r;
                }
            }
            foreach ($uniquesByPid as $pid => $uniques) {
                $rs = Db::name('store_product_attr_value')->where('product_id', $pid)->whereIn('unique', array_keys($uniques))
                    ->field('value_id,product_id,unique,unit,box_spec')->select()->toArray();
                foreach ($rs as $r) {
                    $byPair[(int)$r['product_id'] . "\0" . (string)$r['unique']] = $r;
                }
            }
        } catch (\Throwable $e) {
            // 读侧容错：查不到就退回商品级，不让历史订单报错
        }
        return [$byValue, $byPair];
    }

    /**
     * @return array{0:array<int,string>,1:array<int,string>} [product_id=>unit_name, product_id=>box_spec]
     */
    private static function loadProductDefaults(array $productIds): array
    {
        $units = [];
        $boxes = [];
        $productIds = array_values(array_filter(array_map('intval', $productIds)));
        if (!$productIds) {
            return [$units, $boxes];
        }
        try {
            $units = Db::name('store_product')->whereIn('product_id', $productIds)->column('unit_name', 'product_id');
        } catch (\Throwable $e) {
            $units = [];
        }
        try {
            $boxes = Db::name('meishida_product_ext')->whereIn('product_id', $productIds)->column('box_spec', 'product_id');
        } catch (\Throwable $e) {
            $boxes = [];
        }
        return [$units, $boxes];
    }
}
