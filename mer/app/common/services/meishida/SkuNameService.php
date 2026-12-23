<?php
// +----------------------------------------------------------------------
// | 每食达 · 规格名称（SKU 显示名）口径与 SKU 匹配优先级（B1 · 2026-12-23）
// +----------------------------------------------------------------------
// | 背景：CRMEB 的 eb_store_product_attr_value.sku 既是「规格名」又是 C 端
// |   「选中规格值逗号串 → SKU」的匹配键，所以运营想给规格起名叫「大包装」「A款」
// |   就必须把「显示名」与「匹配身份」拆开：
// |
// |   · 身份 = unique（历史哈希，改名不动）；多规格另有组合键 combo（规格值拼串）
// |   · 显示名 = sku 列，可自由命名（中文/英文/数字/斜杠/空格…）
// |
// | 本类是规格名称规则的唯一实现，改口径只改这里：
// |   1) 清洗与校验（写入侧）：clean() / problem() / message()
// |   2) 组合键派生（身份侧）：comboKey() / comboOfRow()
// |   3) SKU 查找优先级（读取/下单匹配）：lookup()
// |
// | 契约：≤32 字符；去首尾空白；内部连续空白压一个；不允许控制字符；
// |   不允许英文逗号「,」（C 端组合键分隔符）与「-!-」（attr_values 分隔符）。
// |
// | 匹配优先级（下单 / 购物车）：value_id → 规格名精确 → unique → 组合串。
// |   老 SKU（规格名仍是拼串）在 ②③④ 三档都能命中，行为不变。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class SkuNameService
{
    /** 规格名称上限（业务口径；列宽 varchar(128) 留余量） */
    const MAX = 32;

    /** 校验结果码 */
    const CODE_BLANK = 'blank';
    const CODE_CONTROL = 'control';
    const CODE_COMMA = 'comma';
    const CODE_SEPARATOR = 'separator';
    const CODE_TOO_LONG = 'too_long';

    /** eb_store_product_attr.attr_values 的分隔符（改规格名不能撞上它） */
    const ATTR_VALUE_SEP = '-!-';

    /**
     * 写入前清洗：转字符串、去控制字符、去首尾空白、内部连续空白压一个、按字符数截断。
     * 校验不通过的场景由 problem() 先拦下并报 400，这里的截断只作为最后一道防线。
     */
    public static function clean($raw): string
    {
        if (is_array($raw) || is_object($raw)) return '';
        $v = (string)$raw;
        if ($v === '') return '';
        // 控制字符（含换行/制表）一率不当规格名内容，直接剔除，避免落库后不可见字符作乱
        $v = preg_replace('/[\x00-\x1F\x7F]/', ' ', $v) ?? $v;
        $v = preg_replace('/\s+/u', ' ', $v) ?? $v;
        $v = trim($v);
        if ($v === '') return '';
        if (mb_strlen($v) > self::MAX) $v = mb_substr($v, 0, self::MAX);
        return $v;
    }

    /**
     * 校验一个「运营填进来的规格名」是否可用。
     * @return string|null null = 合格；否则返回 CODE_* 供 message() 生成提示
     */
    public static function problem($raw): ?string
    {
        if (is_array($raw) || is_object($raw)) return self::CODE_BLANK;
        $v = (string)$raw;
        if ($v === '') return self::CODE_BLANK;
        // 先看原始串里的控制字符（清洗会把它们抹成空格，抹掉就查不出来了）
        if (preg_match('/[\x00-\x1F\x7F]/', $v)) return self::CODE_CONTROL;
        $v = trim($v);
        if ($v === '') return self::CODE_BLANK;
        if (strpos($v, ',') !== false) return self::CODE_COMMA;
        if (strpos($v, self::ATTR_VALUE_SEP) !== false) return self::CODE_SEPARATOR;
        $collapsed = preg_replace('/\s+/u', ' ', $v) ?? $v;
        if (mb_strlen(trim($collapsed)) > self::MAX) return self::CODE_TOO_LONG;
        return null;
    }

    /** 运营能看懂的错误话术；$rowLabel 形如「第 2 行」 */
    public static function message(string $code, string $rowLabel = ''): string
    {
        $head = $rowLabel !== '' ? $rowLabel : '规格名';
        switch ($code) {
            case self::CODE_BLANK:
                return $head . '规格名不能为空';
            case self::CODE_CONTROL:
                return $head . '规格名不能含换行、制表等控制字符';
            case self::CODE_COMMA:
                return $head . '规格名不能含英文逗号（逗号是规格组合的分隔符），可改用「/」或空格';
            case self::CODE_SEPARATOR:
                return $head . '规格名不能含「-!-」这三个字符';
            case self::CODE_TOO_LONG:
                return $head . '规格名最多 ' . self::MAX . ' 个字符';
            default:
                return $head . '规格名不合规';
        }
    }

    /** 列表行号 → 「第 N 行」（i 为 0 起的下标，只在提示里用） */
    public static function rowLabel(int $i): string
    {
        return '第 ' . ($i + 1) . ' 行';
    }

    /** 「第 N 行「名称」」—— 指认到具体是哪一行 */
    public static function rowLabelOf(int $i, $name = ''): string
    {
        $name = self::clean($name);
        return $name !== '' ? self::rowLabel($i) . '「' . $name . '」' : self::rowLabel($i);
    }

    /**
     * 规格值组合键（C 端「选中值逗号串」就是这个）。
     * 入参兼容三种历史形状：['a','b'] / [['value'=>'a'],…] / '{"规格":"a"}' / '["a"]'。
     */
    public static function comboKey($detail): string
    {
        if ($detail === null || $detail === '') return '';
        if (is_string($detail)) {
            $trim = trim($detail);
            if ($trim === '') return '';
            if ($trim[0] === '[' || $trim[0] === '{') {
                $decoded = json_decode($trim, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    if (is_array($decoded)) return self::comboKey($decoded);
                    if (is_scalar($decoded)) return self::comboKey([$decoded]);
                }
            }
            // 不是 JSON：历史行可能直接把组合串存在这里
            return $trim;
        }
        if (!is_array($detail)) return '';
        $parts = [];
        foreach ($detail as $item) {
            if (is_array($item)) {
                $item = $item['value'] ?? ($item['attr_value'] ?? '');
            }
            if (is_array($item) || is_object($item)) continue;
            $v = trim((string)$item);
            if ($v === '') continue;
            $parts[] = $v;
        }
        return implode(',', $parts);
    }

    /**
     * 一行的「身份组合键」：优先用 detail 列（规格值，改名不动），
     * detail 为空（单规格 / 历史行未写）时退回 sku 列本身。
     *
     * 入参不做 array 强约束：调用点既可能给数组（toArray 之后），也可能给 think\Model
     * （getWhere 预载关联时是模型对象）。模型走 ArrayAccess 取列，不受 $hidden/$visible 影响。
     */
    public static function comboOfRow($row): string
    {
        if (is_object($row) && !($row instanceof \ArrayAccess)) {
            $row = method_exists($row, 'toArray') ? $row->toArray() : (array)$row;
        }
        if (!is_array($row) && !($row instanceof \ArrayAccess)) return '';
        $detail = $row['detail'] ?? '';
        $combo = self::comboKey($detail);
        if ($combo !== '') return $combo;
        return trim((string)($row['sku'] ?? ''));
    }

    /**
     * 在一组 SKU 行里按「value_id → 规格名 → unique → 组合串」找一行。
     * 与 ProductAttrValueRepository::resolveSku() 同口径（那边走 SQL，这边走内存）。
     *
     * @param array  $rows  SKU 行集合（需含 value_id / sku / unique，可选 detail；可含 think\Model）
     * @param string $hint  C 端 / 老端传上来的任一种标识
     * @return array|null 命中行（统一成数组返回，调用方不必再判模型/数组）
     */
    public static function lookup(array $rows, $hint): ?array
    {
        $hit = self::lookupRow($rows, $hint);
        if ($hit === null) return null;
        if (is_array($hit)) return $hit;
        if (method_exists($hit, 'toArray')) return (array)$hit->toArray();
        // 既不是数组又没 toArray：按已知列名逐个取（think\Model 走 ArrayAccess）
        $out = [];
        foreach (['value_id', 'sku', 'unique', 'detail', 'name', 'combo'] as $k) {
            if (isset($hit[$k])) $out[$k] = $hit[$k];
        }
        return $out;
    }

    /** 内部命中逻辑，原样返回命中的那一项（数组或模型） */
    private static function lookupRow(array $rows, $hint)
    {
        if (is_array($hint) || is_object($hint)) return null;
        $hint = trim((string)$hint);
        if ($rows === []) return null;
        // ① value_id（新端最稳：详情接口每个 SKU 都下发 value_id）
        if ($hint !== '' && ctype_digit($hint)) {
            foreach ($rows as $r) {
                if ((string)($r['value_id'] ?? '') === $hint) return $r;
            }
        }
        if ($hint === '') return null;
        // ② 规格名精确匹配
        foreach ($rows as $r) {
            if ((string)($r['sku'] ?? '') === $hint) return $r;
        }
        // ③ historical unique（老端只认这个，改名不动它）
        foreach ($rows as $r) {
            if ((string)($r['unique'] ?? '') === $hint) return $r;
        }
        // ④ 规格值组合串（老 SKU 的规格名就等于拼串，这一档兜住改名前的旧组合）
        foreach ($rows as $r) {
            if (self::comboOfRow($r) === $hint) return $r;
        }
        return null;
    }

    /**
     * 找出重名的行，返回 [[name, [下标…]], …]；只报真的重复的。
     */
    public static function duplicates(array $names): array
    {
        $groups = [];
        foreach ($names as $i => $nm) {
            $nm = self::clean($nm);
            if ($nm === '') continue;
            $groups[$nm][] = $i;
        }
        $out = [];
        foreach ($groups as $nm => $idx) {
            if (count($idx) > 1) $out[] = [(string)$nm, array_values($idx)];
        }
        return $out;
    }

    /** 重名提示：「第 2 行规格名与第 1 行重复」 */
    public static function duplicateMessage(array $duplicates): string
    {
        $parts = [];
        foreach ($duplicates as $dup) {
            [$name, $idx] = $dup;
            $lines = array_map(static fn($i) => self::rowLabel((int)$i), $idx);
            $parts[] = '规格名「' . $name . '」在' . implode('、', $lines) . '重复';
        }
        return implode('；', $parts);
    }
}
