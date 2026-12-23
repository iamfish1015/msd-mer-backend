<?php
// +----------------------------------------------------------------------
// | 每食达 · 规格级「售卖单位 / 包装规格」口径（B1 · 2026-12-23）
// +----------------------------------------------------------------------
// | 背景：eb_store_product_attr_value 原本没有 unit / box_spec 列，单位与包装规格只能挂在
// |   商品级（eb_store_product.unit_name / eb_meishida_product_ext.box_spec）。多规格商品里
// |   「1箱=20包」和「1袋=10包」这种一规格一单位的写法存不住，运营填了也只落个商品级。
// |
// | 本类是三处口径的唯一实现，改口径只改这里：
// |   1) 写入清洗（去首尾空白 / 长度上限）—— 写入侧调用 clean()；
// |   2) 读取回退（SKU 自己的值 → 商品级），缺失永不返回 null —— 读取侧调用 unitOf()/boxSpecOf()；
// |   3) 列表卡片单位（默认 SKU 的单位 → 商品级 unit_name）—— applyCardUnits()。
// |
// | 字段契约（与商户端 6 列规格表 / PC 发布页已约定，勿改名）：
// |   入参：skus[].unit（售卖单位，≤16）、skus[].box_spec（包装规格，≤64）
// |   出参：skus[].unit / skus[].box_spec；商品级仍保留 unit_name / box_spec 兼容旧调用方
// |
// | DDL 未执行时的行为（部署顺序容错，不是兜底编造）：available() 检测不到列 →
// |   读侧一律回退商品级、写侧不写这两列，接口不会因为少列而 500。DDL 执行 + Swoole 热重载后自动生效。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class SkuUnitService
{
    /** eb_store_product_attr_value.unit varchar(16) */
    const UNIT_MAX = 16;
    /** eb_store_product_attr_value.box_spec varchar(64) */
    const BOX_SPEC_MAX = 64;
    /**
     * 规格名称（sku 列）业务上限：2026-12-23 放开自由命名后收口到 32 字。
     * 规则（清洗/校验/提示/重名）已迁到 SkuNameService，这里只留常量给旧的调用口径用。
     */
    const SKU_NAME_MAX = 32;

    /** @var bool|null 规格单位/包装规格列是否已就绪（进程内记忆一次） */
    private static $available = null;

    /**
     * 规格级 unit / box_spec 两列是否已存在（DDL 未执行时全站退回商品级口径，不抛错）。
     *
     * 用一次 `SELECT unit FROM eb_store_product_attr_value LIMIT 1` 探活：
     * 表名交给框架解析（不吃死 eb_ 前缀），列不存在时 MySQL 只报语句级错误、不影响事务。
     * 进程内只探一次（Swoole 常驻 worker）；DDL 后 hot reload 会换掉 worker，自然重新探测。
     */
    public static function available(): bool
    {
        if (self::$available !== null) return self::$available;
        try {
            Db::name('store_product_attr_value')->field('unit')->limit(1)->select();
            self::$available = true;
        } catch (\Throwable $e) {
            self::$available = false;
        }
        return self::$available;
    }

    /** 仅供断言/测试脚本重置进程内记忆 */
    public static function resetAvailabilityCache(): void
    {
        self::$available = null;
    }

    /**
     * 写入前清洗：转字符串、去首尾空白、按字符数截断到上限。
     * 不做「猜」—— 超长直接截断会静默丢字，因此另配 assertLength() 供写入侧报 400。
     */
    public static function clean($value, int $max): string
    {
        if (is_array($value) || is_object($value)) return '';
        $v = trim((string)$value);
        // 去掉换行/制表等控制字符（规格名与单位都是单行文本）
        $v = str_replace(["\r", "\n", "\t", "\0", "\x0B"], ' ', $v);
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? $v);
        if ($v === '') return '';
        if (mb_strlen($v) > $max) $v = mb_substr($v, 0, $max);
        return $v;
    }

    /** 清洗后是否超长（true = 该报 400，而不是静默截断） */
    public static function tooLong($value, int $max): bool
    {
        if (is_array($value) || is_object($value)) return false;
        return mb_strlen(trim((string)$value)) > $max;
    }

    /**
     * 单条 SKU 的售卖单位：SKU 自己的值 → 商品级 unit_name。
     * @param array  $row      SKU 行（可来自 eb_store_product_attr_value 或已组装数组）
     * @param string $fallback 商品级 eb_store_product.unit_name
     */
    public static function unitOf(array $row, string $fallback = ''): string
    {
        $v = self::clean($row['unit'] ?? '', self::UNIT_MAX);
        if ($v !== '') return $v;
        return self::clean($fallback, self::UNIT_MAX);
    }

    /**
     * 单条 SKU 的包装规格：SKU 自己的值 → 商品级 eb_meishida_product_ext.box_spec。
     */
    public static function boxSpecOf(array $row, string $fallback = ''): string
    {
        $v = self::clean($row['box_spec'] ?? '', self::BOX_SPEC_MAX);
        if ($v !== '') return $v;
        return self::clean($fallback, self::BOX_SPEC_MAX);
    }

    /**
     * 按商品取「商品级默认值」：unit_name + ext.box_spec（一次查询，供读取侧回退用）。
     * @return array{unit:string,box_spec:string}
     */
    public static function productDefaults(int $productId): array
    {
        $out = ['unit' => '', 'box_spec' => ''];
        if ($productId <= 0) return $out;
        $out['unit'] = self::clean(Db::name('store_product')->where('product_id', $productId)->value('unit_name') ?? '', self::UNIT_MAX);
        try {
            $out['box_spec'] = self::clean(Db::name('meishida_product_ext')->where('product_id', $productId)->value('box_spec') ?? '', self::BOX_SPEC_MAX);
        } catch (\Throwable $e) {
            $out['box_spec'] = '';
        }
        return $out;
    }

    /** 商品级包装规格（只取 ext.box_spec；失败返回空串） */
    public static function productBoxSpec(int $productId): string
    {
        if ($productId <= 0) return '';
        try {
            return self::clean(Db::name('meishida_product_ext')->where('product_id', $productId)->value('box_spec') ?? '', self::BOX_SPEC_MAX);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 给一组 SKU 行补上「回退后」的 unit / box_spec（原地返回新数组，不改入参）。
     * @param array  $rows     SKU 行集合
     * @param string $fbUnit   商品级 unit_name
     * @param string $fbBoxSpec 商品级 box_spec
     * @param string $keyUnit  输出键名（默认 unit）
     * @param string $keyBox   输出键名（默认 box_spec）
     */
    public static function decorate(array $rows, string $fbUnit, string $fbBoxSpec, string $keyUnit = 'unit', string $keyBox = 'box_spec'): array
    {
        $out = [];
        foreach ($rows as $k => $row) {
            $row = is_array($row) ? $row : [];
            $row[$keyUnit] = self::unitOf($row, $fbUnit);
            $row[$keyBox] = self::boxSpecOf($row, $fbBoxSpec);
            $out[$k] = $row;
        }
        return $out;
    }

    /**
     * C 端详情：$product['sku'] 是「规格值逗号串 → SKU 行」的映射，逐条补 unit / box_spec。
     */
    public static function decorateSkuMap(array $skuMap, string $fbUnit, string $fbBoxSpec): array
    {
        foreach ($skuMap as $k => $row) {
            $row = is_array($row) ? $row : [];
            $row['unit'] = self::unitOf($row, $fbUnit);
            $row['box_spec'] = self::boxSpecOf($row, $fbBoxSpec);
            $skuMap[$k] = $row;
        }
        return $skuMap;
    }

    /**
     * 列表卡片单位：把商品级 unit_name 换成「默认 SKU 的售卖单位」，取不到则保留商品级。
     * 列表只有「起价 + 单位」一个槽位，多规格取默认选中（is_default_select=1）那条，
     * 没有再取第一条可见 SKU —— 与前端默认展示的规格保持一致。
     *
     * @param array $list 商品卡行集合（引用传入，原地改 unit_name）
     */
    public static function applyCardUnits(array &$list): void
    {
        if (!$list || !self::available()) return;
        $ids = [];
        foreach ($list as $row) {
            $pid = (int)($row['product_id'] ?? 0);
            if ($pid > 0) $ids[$pid] = true;
        }
        if (!$ids) return;
        $map = self::defaultSkuUnits(array_keys($ids));
        if (!$map) return;
        foreach ($list as $i => $row) {
            $pid = (int)($row['product_id'] ?? 0);
            if ($pid > 0 && !empty($map[$pid])) $list[$i]['unit_name'] = $map[$pid];
        }
    }

    /**
     * 批量取「默认 SKU 的售卖单位」：product_id => unit（只含非空值）。
     */
    public static function defaultSkuUnits(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (!$ids) return [];
        try {
            $rows = Db::name('store_product_attr_value')->whereIn('product_id', $ids)
                ->field('product_id,value_id,unit,is_show,is_default_select')
                ->order('value_id', 'asc')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $picked = [];
        $seen = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            if (isset($seen[$pid])) continue;
            $unit = self::clean($r['unit'] ?? '', self::UNIT_MAX);
            if ($unit === '') continue;
            $visible = (int)($r['is_show'] ?? 1) === 1;
            $isDefault = (int)($r['is_default_select'] ?? 0) === 1;
            // 优先级：可见+默认 > 可见 > 任意（顺序由 value_id 保证稳定）
            $rank = $isDefault && $visible ? 3 : ($visible ? 2 : 1);
            if (!isset($picked[$pid]) || $rank > $picked[$pid][0]) {
                $picked[$pid] = [$rank, $unit];
            }
            if ($rank === 3) $seen[$pid] = true;
        }
        $out = [];
        foreach ($picked as $pid => $pair) $out[$pid] = $pair[1];
        return $out;
    }

    /**
     * 读侧统一出口：把「商品级 + SKU 级」合成最终下发的 unit / box_spec /
     * 供 readBack()/detail() 这类逐行组装的地方复用。
     * @return array{unit:string,box_spec:string}
     */
    public static function resolve(array $skuRow, array $productDefaults): array
    {
        return [
            'unit' => self::unitOf($skuRow, (string)($productDefaults['unit'] ?? '')),
            'box_spec' => self::boxSpecOf($skuRow, (string)($productDefaults['box_spec'] ?? '')),
        ];
    }
}
