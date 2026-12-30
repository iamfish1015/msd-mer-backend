<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品「口径」唯一真源（2026-12-21）
// +----------------------------------------------------------------------
// | 老板 2026-12-21 14:51 拍板：**在售 = 审核通过 + 已上架 + 有库存**
// |   SQL：is_del=0 AND is_show=1 AND status=1 AND audit_status IN (1,3) AND stock>0
// |   2026-12-30：audit_status=1 且仍在售 = 在售商品改价/资料待审（kept_online），买家仍可购买 → 仍算在售
// |
// | 为什么要单独一个类：
// |   改造前「在售」口径散在 4 处（商品库页签 / 商品库列表 / 商户端列表 / 商户列表在售数），
// |   每处都只写了 status=1&is_show=1，漏了 audit_status=3 与 stock>0 →
// |   页签写 82、点进去 108，运营看到的数字对不上。口径只允许在本类定义一次。
// |
// | 使用约定：
// |   · 别名 p = eb_store_product，e = eb_meishida_product_ext（调用方查询里必须已 join e）
// |   · 页签计数用 tabSumExprs()，列表筛选用 applyOnSale()/applyOffShelf()，
// |     合计用 summarySelect()/querySummary()，分类树计数用 aggFields()
// |   · 本类只出 SQL 片段与纯函数，不直接查库（合计除外，见 querySummary）
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6ProductCaliber
{
    /** 在售（老板 2026-12-21 拍板口径）：审核通过 + 已上架 + 有库存 */
    public const ON_SALE_TEXT = '在售 = 审核通过(audit_status=3) + 已上架(is_show=1) + 上架状态(status=1) + 有库存(stock>0)，且未删除';

    /** 页签 key → 中文（顺序即页面顺序；前端展示/文档对齐用） */
    public const TAB_TEXT = [
        'all' => '全部',
        'draft' => '草稿',
        'pending' => '待审核',
        'rejected' => '已驳回',
        'approved' => '已通过',
        'on_sale' => '在售',
        'off_shelf' => '已下架',
        'no_ext' => '无审核记录',
        'deleted' => '回收站',
        'sold_out' => '缺货',
        'sold_off' => '已售罄',
    ];

    /** 分类树 / 计数可用 scope（all=全部有效商品） */
    public const SCOPES = ['all', 'on_sale', 'pending', 'draft', 'rejected', 'approved'];

    /** scope → 聚合列名（V6CategoryFilter::aggFields 同源） */
    public const SCOPE_AGG = [
        'all' => 'c_all',
        'on_sale' => 'c_on_sale',
        'pending' => 'c_pending',
        'draft' => 'c_draft',
        'rejected' => 'c_rejected',
        'approved' => 'c_approved',
    ];

    // ==================================================================
    // SQL 片段
    // ==================================================================

    /**
     * 在售条件（默认别名 p/e）
     * 2026-12-30：在售商品改供货价/资料进待审期间保持上架（kept_online，e.audit_status=1 且 is_show=1）
     *   → 仍算在售，不许从「在售」清单里消失（否则平台改价审核期间在售页签看不到这件商品）；
     *   新商品待审是 is_show=0，不会混入。故 audit_status 取 1 或 3；未上架/无库存/非上架状态仍不算。
     */
    public static function onSaleSql(string $p = 'p', string $e = 'e'): string
    {
        return $p . '.is_del = 0'
            . ' AND ' . $p . '.is_show = 1'
            . ' AND ' . $p . '.status = 1'
            . ' AND ' . $e . '.audit_status IN (1, 3)'
            . ' AND COALESCE(' . $p . '.stock, 0) > 0';
    }

    /**
     * 非在售（= 审核通过但不可售）：在售的**补集**。
     * 必须含 stock<=0，否则 approved = on_sale + off_shelf 恒等式会被打破（缺货的已通过商品会凭空消失）。
     */
    public static function offShelfSql(string $p = 'p', string $e = 'e'): string
    {
        return $p . '.is_del = 0'
            . ' AND ' . $e . '.audit_status = 3'
            . ' AND (' . $p . '.status <> 1 OR ' . $p . '.is_show <> 1 OR COALESCE(' . $p . '.stock, 0) <= 0)';
    }

    /** 售价口径（与行展示 formatRow 同源：min_price>0 取 min_price，否则 price） */
    public static function salePriceSql(string $p = 'p'): string
    {
        return '(CASE WHEN ' . $p . '.min_price > 0 THEN ' . $p . '.min_price ELSE ' . $p . '.price END)';
    }

    /** 在售条件下推（列表筛选；e 必须已 join） */
    public static function applyOnSale($q, string $p = 'p', string $e = 'e'): void
    {
        $q->whereRaw(self::onSaleSql($p, $e));
    }

    /** 非在售条件下推（「已下架」页签：审核通过但不可售） */
    public static function applyOffShelf($q, string $p = 'p', string $e = 'e'): void
    {
        $q->whereRaw(self::offShelfSql($p, $e));
    }

    /** 任意 scope 条件下推（分类树 scope 与列表页签同源） */
    public static function applyScope($q, string $scope, string $p = 'p', string $e = 'e'): void
    {
        $scope = self::normalizeScopeValue($scope);
        if ($scope === 'on_sale') {
            $q->whereRaw(self::onSaleSql($p, $e));
        } elseif ($scope === 'pending') {
            $q->where($e . '.audit_status', 1);
        } elseif ($scope === 'draft') {
            $q->where($e . '.audit_status', 0);
        } elseif ($scope === 'rejected') {
            $q->where($e . '.audit_status', 2);
        } elseif ($scope === 'approved') {
            $q->where($e . '.audit_status', 3);
        }
        // all：只保留调用方已有的 where 条件
    }

    /** scope 规整：认页签名与别名；非法值返回原串（由调用方校验/报 400） */
    public static function normalizeScopeValue(string $scope): string
    {
        $scope = strtolower(trim($scope));
        $alias = [
            'passed' => 'approved', 'approved' => 'approved', 'on_shelves' => 'on_sale',
            'onsale' => 'on_sale', 'wait' => 'pending', 'auditing' => 'pending', 'refused' => 'rejected',
        ];
        if (isset($alias[$scope])) {
            return $alias[$scope];
        }
        return $scope;
    }

    /**
     * 商品库页签 SUM 表达式（与列表筛选**同一口径**；商品库/回收站/审核台计数都能用）。
     * 注意：e 用 LEFT JOIN 时，无 ext 行的商品只进 all/no_ext，不进任何审核态页签。
     * @return array<string,string> key => SQL
     */
    public static function tabSumExprs(string $p = 'p', string $e = 'e'): array
    {
        $onSale = self::onSaleSql($p, $e);
        $offShelf = self::offShelfSql($p, $e);
        return [
            'all_c' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 THEN 1 ELSE 0 END)',
            'draft' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 AND ' . $e . '.audit_status = 0 THEN 1 ELSE 0 END)',
            'pending' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 AND ' . $e . '.audit_status = 1 THEN 1 ELSE 0 END)',
            'rejected' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 AND ' . $e . '.audit_status = 2 THEN 1 ELSE 0 END)',
            'approved' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 AND ' . $e . '.audit_status = 3 THEN 1 ELSE 0 END)',
            'on_sale' => 'SUM(CASE WHEN ' . $onSale . ' THEN 1 ELSE 0 END)',
            'off_shelf' => 'SUM(CASE WHEN ' . $offShelf . ' THEN 1 ELSE 0 END)',
            'no_ext' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 AND ' . $e . '.product_id IS NULL THEN 1 ELSE 0 END)',
            'deleted' => 'SUM(CASE WHEN ' . $p . '.is_del = 1 THEN 1 ELSE 0 END)',
            'sold_out' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 AND COALESCE(' . $p . '.stock, 0) <= 0 AND ' . $p . '.is_show = 1 THEN 1 ELSE 0 END)',
            'sold_off' => 'SUM(CASE WHEN ' . $p . '.is_del = 0 AND COALESCE(' . $p . '.stock, 0) <= 0 AND ' . $p . '.is_show = 0 THEN 1 ELSE 0 END)',
        ];
    }

    /**
     * 分类树计数聚合列（一次 GROUP BY 出全树所需的全部 scope 计数）。
     * @return string
     */
    public static function aggFields(string $p = 'p', string $e = 'e'): string
    {
        $onSale = self::onSaleSql($p, $e);
        return 'COUNT(*) AS c_all,'
            . ' SUM(CASE WHEN ' . $onSale . ' THEN 1 ELSE 0 END) AS c_on_sale,'
            . ' SUM(CASE WHEN ' . $e . '.audit_status = 1 THEN 1 ELSE 0 END) AS c_pending,'
            . ' SUM(CASE WHEN ' . $e . '.audit_status = 0 THEN 1 ELSE 0 END) AS c_draft,'
            . ' SUM(CASE WHEN ' . $e . '.audit_status = 2 THEN 1 ELSE 0 END) AS c_rejected,'
            . ' SUM(CASE WHEN ' . $e . '.audit_status = 3 THEN 1 ELSE 0 END) AS c_approved';
    }

    /**
     * 合计（summary）SUM 表达式。
     * 口径（老板 2026-12-21 问「合计行按件数/售价/库存，还是加供货价/毛利」→ 全量都给）：
     *   · stock_sum                = SUM(COALESCE(stock,0))                库存合计
     *   · price_sum                = SUM(售价)                             按件（每 SKU 一行）售价合计
     *   · price_stock_sum          = SUM(售价 × stock)                     货值合计（老板说的「售价×库存」）
     *   · cost_sum                 = SUM(cost)  仅 cost>0                  供货价按件合计（没录成本的不进，单独给 missing_cost_count）
     *   · cost_stock_sum           = SUM(cost × stock) 仅 cost>0           供货价货值合计
     *   · gross_profit_sum         = SUM(售价 - cost) 仅 cost>0 且 售价>0   单件毛利额合计（老板说的「加毛利」）
     *   · gross_profit_stock_sum   = SUM((售价 - cost) × stock)            毛利货值合计
     * 成本<=0 视为「未录成本」：不进任何成本/毛利合计（禁止拿 0 当成本算 100% 毛利），条数见 missing_cost_count。
     */
    public static function summarySelect(string $p = 'p', string $e = 'e', bool $withCost = true): string
    {
        $price = self::salePriceSql($p);
        $cost = 'COALESCE(' . $p . '.cost, 0)';
        $stock = 'COALESCE(' . $p . '.stock, 0)';
        $sql = 'COUNT(*) AS product_count,'
            . ' COALESCE(SUM(' . $stock . '), 0) AS stock_sum,'
            . ' SUM(CASE WHEN ' . $p . '.stock IS NULL THEN 1 ELSE 0 END) AS stock_missing_count,'
            . ' SUM(' . $price . ') AS price_sum,'
            . ' SUM(' . $price . ' * ' . $stock . ') AS price_stock_sum,'
            . ' SUM(CASE WHEN ' . $cost . ' <= 0 THEN 1 ELSE 0 END) AS missing_cost_count';
        if (!$withCost) {
            return $sql;
        }
        return $sql
            . ', SUM(CASE WHEN ' . $cost . ' > 0 THEN ' . $cost . ' END) AS cost_sum'
            . ', SUM(CASE WHEN ' . $cost . ' > 0 THEN ' . $cost . ' * ' . $stock . ' END) AS cost_stock_sum'
            . ', SUM(CASE WHEN ' . $cost . ' > 0 AND ' . $price . ' > 0 THEN ' . $price . ' - ' . $cost . ' END) AS gross_profit_sum'
            . ', SUM(CASE WHEN ' . $cost . ' > 0 AND ' . $price . ' > 0 THEN (' . $price . ' - ' . $cost . ') * ' . $stock . ' END) AS gross_profit_stock_sum';
    }

    /**
     * 按当前查询条件（筛选后全量，不是当前页）算合计。
     * @param mixed $q  已带全部 where 的查询构造器（含需要的 join；不要先 order/page）
     * @param bool  $withCost 无成本权限时 false → 成本/毛利字段返回 null（不泄露基数）
     * @return array
     */
    public static function querySummary($q, bool $withCost = true): array
    {
        // 与 productTabCounts 同样避坑：think-orm 在个别聚合查询上 find() 返回 null，
        // 统一用 select() 取首行（聚合无 group by 时恒为 1 行）。
        $rows = (clone $q)->field(self::summarySelect('p', 'e', $withCost))->select()->toArray();
        $row = (is_array($rows) && isset($rows[0])) ? $rows[0] : null;
        if (!is_array($row)) {
            throw new \RuntimeException('summary query failed');
        }
        return self::formatSummary($row, $withCost);
    }

    /** 聚合行 → summary 对象（金额两位小数字符串；取不到/没权限=null，不用 0 兜底） */
    public static function formatSummary(array $row, bool $withCost = true): array
    {
        $money = static function ($v) {
            return $v === null ? null : V6Support::moneyOrNull($v);
        };
        $priceSum = isset($row['price_sum']) ? (float)$row['price_sum'] : 0.0;
        $grossSum = isset($row['gross_profit_sum']) ? (float)$row['gross_profit_sum'] : null;
        $rate = null;
        if ($withCost && $grossSum !== null && $priceSum > 0) {
            $rate = round($grossSum / $priceSum * 100, 2);
        }
        return [
            'product_count' => (int)($row['product_count'] ?? 0),
            'stock_sum' => (int)($row['stock_sum'] ?? 0),
            'stock_missing_count' => (int)($row['stock_missing_count'] ?? 0),
            'price_sum' => $money($row['price_sum'] ?? null),
            'price_stock_sum' => $money($row['price_stock_sum'] ?? null),
            'cost_sum' => $withCost ? $money($row['cost_sum'] ?? null) : null,
            'cost_stock_sum' => $withCost ? $money($row['cost_stock_sum'] ?? null) : null,
            'gross_profit_sum' => $withCost ? $money($row['gross_profit_sum'] ?? null) : null,
            'gross_profit_stock_sum' => $withCost ? $money($row['gross_profit_stock_sum'] ?? null) : null,
            'gross_profit_rate' => $rate,
            'missing_cost_count' => (int)($row['missing_cost_count'] ?? 0),
            'cost_visible' => $withCost ? 1 : 0,
            'unit' => '元',
        ];
    }

    /** 口径声明（拼进响应体 caliber，前端原样可展示） */
    public static function lines(): array
    {
        return [
            'on_sale' => self::ON_SALE_TEXT,
            'on_sale_filter' => '列表筛选：传 on_sale=1 直接按在售口径筛；兼容旧调用 status=1（原「在售」页签）→ 自动按在售口径（含 audit_status=3 与 stock>0），不再出现「页签 82 / 列表 108」',
            'off_shelf' => '已下架 = 审核通过(audit_status=3) 但不满足在售（status<>1 或 is_show<>1 或 stock<=0）；保证 approved = on_sale + off_shelf',
            'product_tabs' => '商品库页签（与列表筛选同源，同一方法生成）：draft=0 / pending=1 / rejected=2 / approved=3 / on_sale=在售口径 / off_shelf=已通过非在售 / no_ext=无审核记录 / deleted=回收站 / sold_out=缺货 / sold_off=已售罄',
            'summary' => '合计行 = 筛选后全量（非当前页）：stock_sum 库存合计；price_sum 按件售价合计；price_stock_sum 货值(售价×库存)；cost_sum/cost_stock_sum 供货价按件/货值（仅 cost>0，未录成本条数见 missing_cost_count）；gross_profit_sum 单件毛利额合计；gross_profit_stock_sum 毛利货值；金额为两位小数字符串，取不到或无权=null',
            'category_filter' => '分类筛选：cate_id/cate_ids（eb_store_category 平台分类树，父类自动含全部后代）、cate_code/cate_codes（msd_cate_def 采购分类码树，父码自动含后代）；with_children=0 可关掉「含子类」退回精确匹配（默认=1 含子类）',
            'category_count' => '分类树件数：product_count = subtree_count = 本级+全部后代（同一 SQL 聚合后内存汇总，无 N+1）；self_count = 本级；all_self_count/all_subtree_count = 「全部」口径（不受 scope 影响）',
            'category_uncategorized' => 'uncategorized = 不在这棵分类树上的商品数（如 cate_id=0 / cate_code 为空），单独给，避免运营以为总数对不上',
        ];
    }
}
