<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 全局搜索 · 识别规则
// | 职责：把一个搜索词归类（纯数字/单号/名称/尾号/过短），并产出查询过滤条件。
// | 规则真源见 ../01-搜索契约.md §3，改动必须同步文档与 05-演练断言。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class SearchRecognizer
{
    /** 最短搜索词长度（含） */
    const MIN_LEN = 2;
    /** 搜索词最大长度（超出直接截断，防 LIKE 拖库） */
    const MAX_LEN = 32;
    /** 手机尾号长度 */
    const TAIL_LEN = 4;
    /** 单类型默认条数 */
    const DEFAULT_LIMIT = 5;
    /** 单类型最大条数 */
    const MAX_LIMIT = 20;

    const TYPES_PLATFORM = ['orders', 'products', 'merchants', 'buyers', 'batches', 'applies'];
    const TYPES_MERCHANT = ['orders', 'products'];

    /**
     * 归一化：去首尾空白、内部连续空白压成一个、按字符截断到 MAX_LEN。
     * 注意：这里不做 htmlspecialchars（前端渲染用文本节点），也不做 SQL 转义（走绑定参数）。
     */
    public static function normalize($q): string
    {
        $q = (string)$q;
        $q = preg_replace('/\s+/u', ' ', $q);
        $q = $q === null ? '' : trim($q);
        return mb_substr($q, 0, self::MAX_LEN, 'UTF-8');
    }

    /**
     * 识别模式：
     *  too_short  —— 少于 2 字符，不查库
     *  tail       —— 恰好 4 位纯数字，只有显式选择「买家/商户」时才查手机尾号
     *  id_or_sn   —— 6~20 位纯数字：ID / 订单号 / 批次号 精确优先
     *  id         —— 2~5 位纯数字：只做 ID 精确匹配
     *  sn         —— ≥6 位字母数字混合：订单号/条码/批次号 前缀
     *  name       —— 含中文或较短字母：名称前缀模糊
     */
    public static function mode(string $q): string
    {
        $len = mb_strlen($q, 'UTF-8');
        if ($len < self::MIN_LEN) {
            return 'too_short';
        }
        if (preg_match('/^\d+$/', $q) === 1) {
            if ($len === self::TAIL_LEN) {
                return 'tail';
            }
            if ($len >= 6 && $len <= 20) {
                return 'id_or_sn';
            }
            return 'id';
        }
        if (preg_match('/^[A-Za-z0-9]+$/', $q) === 1) {
            return strlen($q) >= 6 ? 'sn' : 'name';
        }
        return 'name';
    }

    /**
     * LIKE 前缀参数：转义 % _ \，再接 %。只做前缀匹配（可走索引），不做 %q%。
     * 例：q="虾" -> "虾%"；q="a_b" -> "a\_b%"
     */
    public static function likePrefix(string $q): string
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        return $escaped . '%';
    }

    /** limit 夹取：默认 5，1~20 */
    public static function clampLimit($limit): int
    {
        if ($limit === null || $limit === '') {
            return self::DEFAULT_LIMIT;
        }
        $limit = (int)$limit;
        if ($limit <= 0) {
            return self::DEFAULT_LIMIT;
        }
        return min(self::MAX_LIMIT, $limit);
    }

    /** 某一端允许的类型（顺序即返回分组顺序） */
    public static function typesForSide(string $side): array
    {
        return $side === 'merchant' ? self::TYPES_MERCHANT : self::TYPES_PLATFORM;
    }

    /**
     * 解析 types 参数（逗号分隔）：
     *  - 空 -> 该端默认全部类型
     *  - 非法项丢弃；全部非法 -> 回落默认
     *  - 商户端只接受 orders/products（其余静默丢弃，不报错，避免前端串端）
     */
    public static function parseTypes($raw, string $side): array
    {
        $allowed = self::typesForSide($side);
        $raw = trim((string)$raw);
        if ($raw === '') {
            return $allowed;
        }
        $picked = [];
        foreach (explode(',', $raw) as $t) {
            $t = strtolower(trim($t));
            if ($t !== '' && in_array($t, $allowed, true) && !in_array($t, $picked, true)) {
                $picked[] = $t;
            }
        }
        return $picked === [] ? $allowed : $picked;
    }

    /**
     * 组装查询过滤条件（仓库层只认这个结构，不再自己判模式）。
     *
     * @param array $opts tail_ok=是否允许手机尾号；mer_id=商户作用域(0=平台)；limit；midword=是否允许 %q%
     */
    public static function filters(string $q, string $mode, array $opts = []): array
    {
        return [
            'q'       => $q,
            'len'     => mb_strlen($q, 'UTF-8'),
            'mode'    => $mode,
            'digits'  => preg_match('/^\d+$/', $q) === 1,
            'like'    => self::likePrefix($q),
            'tail_ok' => !empty($opts['tail_ok']),
            'mer_id'  => (int)($opts['mer_id'] ?? 0),
            'limit'   => self::clampLimit($opts['limit'] ?? self::DEFAULT_LIMIT),
            'midword' => !empty($opts['midword']),
        ];
    }
}
