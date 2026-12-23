<?php
// +----------------------------------------------------------------------
// | 每食达：品牌榜排行（C 端「店铺街」→「品牌榜」，2026-12-23）
// +----------------------------------------------------------------------
// | 口径（唯一真源，只在本文件写一次）：
// |   · 排行对象 = 商户（**对外称「品牌」，内部仍是 merchant**）
// |   · 入榜条件 = merchant.is_del=0 AND merchant.status=1 AND 在售款数 ≥ 1
// |   · 在售款数 = 买家可见口径，与前台商品列表（SpuRepository::getApiSearch）同条件：
// |       p.is_del=0 AND p.is_show=1 AND p.status=1 AND p.mer_status=1
// |       （刻意不加 audit_status / stock 过滤：前台这支查询也不加，榜单数必须等于点进去的数）
// |   · 近 30 天销量 = eb_store_order 中 paid=1 AND is_del=0 AND pay_time≥now-30d 的 total_num 之和
// |   · 近 30 天上新 = 在售商品中 create_time≥now-30d 的款数
// |   · 综合分 = 0.5×归一化(在售款数) + 0.3×归一化(30天销量) + 0.2×归一化(30天上新数)
// |     归一化 = 该项 ÷ 本批最大值 ×100；本批最大值为 0 时该项记 0（无成交时综合分仍算得出）
// |   · 同分排序：销量 → 在售款数 → mer_id 升序（稳定，不会因并发抖动改名次）
// |   · data_ready = 本批「近 30 天有成交」的商户数 ≥ 5；不足则 false（前端显示「销量数据积累中」）
// | 红线：compute() 只读不写库；全类只有 refresh() 写 eb_meishida_brand_rank 一张表。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class BrandRankService
{
    /** 缓存表（不带 eb_ 前缀） */
    const TABLE = 'meishida_brand_rank';

    /** 页签：综合榜 / 热销榜 / 新锐榜 */
    const TABS = ['overall', 'hot', 'new'];

    const DEFAULT_LIMIT = 20;
    const MAX_LIMIT = 50;

    /** 统计窗口（天） */
    const WINDOW_DAYS = 30;

    /** 「有成交数据的商户」少于这个数 → data_ready=false */
    const DATA_READY_MIN_MERCHANTS = 5;

    /** 综合分权重（合计 1.0；score_products/sales/new 已是加权后的分值，三者相加 = score） */
    const W_PRODUCTS = 0.5;
    const W_SALES = 0.3;
    const W_NEW = 0.2;

    /** 深度认证等级（eb_meishida_merchant_ext.cert_level）≥ 此值 → 视为已授权品牌 */
    const AUTHORIZED_CERT_LEVEL = 2;

    // ==================================================================
    // 对外
    // ==================================================================

    /**
     * 实时聚合 + 算分（只读；不写任何表）。
     *
     * @return array 已按综合分排好序、带 rank_no 的行（含全部缓存表字段）
     */
    public function compute(): array
    {
        $since = date('Y-m-d H:i:s', time() - self::WINDOW_DAYS * 86400);

        $onSale = $this->onSaleQuery()
            ->field('p.mer_id AS mer_id, COUNT(*) AS products_on_sale')
            ->group('p.mer_id')
            ->select()->toArray();
        if (!$onSale) return [];

        $fresh = $this->onSaleQuery()
            ->where('p.create_time', '>=', $since)
            ->field('p.mer_id AS mer_id, COUNT(*) AS new_products_30d')
            ->group('p.mer_id')
            ->select()->toArray();

        $sales = Db::name('store_order')
            ->where('paid', 1)->where('is_del', 0)->where('mer_id', '>', 0)
            ->where('pay_time', '>=', $since)
            ->field('mer_id, COUNT(*) AS orders_30d, SUM(total_num) AS qty_30d')
            ->group('mer_id')
            ->select()->toArray();

        $rows = [];
        foreach ($onSale as $r) {
            $mid = (int)$r['mer_id'];
            $rows[$mid] = [
                'mer_id' => $mid,
                'products_on_sale' => (int)$r['products_on_sale'],
                'new_products_30d' => 0,
                'orders_30d' => 0,
                'qty_30d' => 0,
            ];
        }
        foreach ($fresh as $r) {
            $mid = (int)$r['mer_id'];
            if (isset($rows[$mid])) $rows[$mid]['new_products_30d'] = (int)$r['new_products_30d'];
        }
        foreach ($sales as $r) {
            $mid = (int)$r['mer_id'];
            // 无在售商品的商户不进榜：dirty 数据里的历史订单不把「空店」推上榜
            if (!isset($rows[$mid])) continue;
            $rows[$mid]['orders_30d'] = (int)$r['orders_30d'];
            $rows[$mid]['qty_30d'] = (int)$r['qty_30d'];
        }

        return $this->score(array_values($rows));
    }

    /**
     * 算一遍并覆盖写缓存表（先 DELETE 再 INSERT，事务内；表小，无需 TRUNCATE）。
     *
     * @return array{rows:int,computed_at:string,sales_merchants:int,data_ready:bool,list:array}
     */
    public function refresh(): array
    {
        $rows = $this->compute();
        $now = date('Y-m-d H:i:s');
        $insert = [];
        foreach ($rows as $r) {
            $r['computed_at'] = $now;
            $insert[] = $r;
        }

        Db::transaction(function () use ($insert) {
            Db::name(self::TABLE)->delete(true);
            if ($insert) Db::name(self::TABLE)->insertAll($insert);
        });

        $salesMerchants = $this->countSalesMerchants($rows);
        return [
            'rows' => count($insert),
            'computed_at' => $now,
            'sales_merchants' => $salesMerchants,
            'data_ready' => $salesMerchants >= self::DATA_READY_MIN_MERCHANTS,
            'list' => $rows,
        ];
    }

    /**
     * 读榜单（只读缓存；缓存空或表不存在 → 回退实时算一遍，cached=false）。
     *
     * @param mixed $tab   overall|hot|new（非法值按 overall）
     * @param mixed $limit 缺省 20，1..50（越界夹紧，非数字按缺省）
     * @return array{list:array,count:int,tab:string,limit:int,cached:bool,data_ready:bool,sales_merchants:int,computed_at:string}
     */
    public function rank($tab = 'overall', $limit = self::DEFAULT_LIMIT): array
    {
        $tab = self::normalizeTab($tab);
        $limit = self::normalizeLimit($limit);

        [$rows, $cached, $computedAt] = $this->loadRows();
        $rows = $this->arrange($rows, $tab);
        // 名次按当前页签重编（热销榜/新锐榜的 rank_no 是页签内名次，不是综合榜名次）
        foreach ($rows as $i => &$row) {
            $row['rank_no'] = $i + 1;
        }
        unset($row);
        $salesMerchants = $this->countSalesMerchants($rows);
        $page = array_slice($rows, 0, $limit);

        return [
            'list' => $this->decorate($page),
            'count' => count($page),
            'tab' => $tab,
            'limit' => $limit,
            'cached' => $cached,
            'data_ready' => $salesMerchants >= self::DATA_READY_MIN_MERCHANTS,
            'sales_merchants' => $salesMerchants,
            'computed_at' => $computedAt,
        ];
    }

    /** tab 规整：只认 overall/hot/new，其它值（含数组/空）归 overall —— C 端不为拼错参数报错 */
    public static function normalizeTab($tab): string
    {
        $tab = is_string($tab) ? strtolower(trim($tab)) : '';
        return in_array($tab, self::TABS, true) ? $tab : 'overall';
    }

    /** limit 规整：缺省 20，上限 50，下限 1；非标量（如 limit[]=）按缺省 */
    public static function normalizeLimit($limit): int
    {
        if (!is_scalar($limit)) return self::DEFAULT_LIMIT;
        $limit = (int)$limit;
        if ($limit <= 0) return self::DEFAULT_LIMIT;
        return min(self::MAX_LIMIT, $limit);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 在售商品查询骨架（口径见文件头；别名 p=eb_store_product / m=eb_merchant） */
    private function onSaleQuery()
    {
        return Db::name('store_product')->alias('p')
            ->join('merchant m', 'm.mer_id = p.mer_id')
            ->where('m.is_del', 0)
            ->where('m.status', 1)
            ->where('p.is_del', 0)
            ->where('p.is_show', 1)
            ->where('p.status', 1)
            ->where('p.mer_status', 1);
    }

    /** 归一化+加权+排序+编名次 */
    private function score(array $rows): array
    {
        if (!$rows) return [];

        $maxProducts = max(array_column($rows, 'products_on_sale'));
        $maxQty = max(array_column($rows, 'qty_30d'));
        $maxNew = max(array_column($rows, 'new_products_30d'));

        foreach ($rows as &$row) {
            $row['score_products'] = round(self::pct($row['products_on_sale'], $maxProducts) * self::W_PRODUCTS, 2);
            $row['score_sales'] = round(self::pct($row['qty_30d'], $maxQty) * self::W_SALES, 2);
            $row['score_new'] = round(self::pct($row['new_products_30d'], $maxNew) * self::W_NEW, 2);
            $row['score'] = round($row['score_products'] + $row['score_sales'] + $row['score_new'], 2);
        }
        unset($row);

        $rows = $this->arrange($rows, 'overall');
        foreach ($rows as $i => &$row) {
            $row['rank_no'] = $i + 1;
        }
        unset($row);
        return $rows;
    }

    /** 归一化：÷ 本批最大值 ×100；最大值为 0 → 0 */
    private static function pct(int $value, int $max): float
    {
        return $max > 0 ? $value / $max * 100 : 0.0;
    }

    /** 按页签排序（不改原顺序；返回新数组） */
    private function arrange(array $rows, string $tab): array
    {
        usort($rows, function ($a, $b) use ($tab) {
            if ($tab === 'hot') {
                return [$b['qty_30d'], $b['orders_30d'], $b['products_on_sale'], $a['mer_id']]
                    <=> [$a['qty_30d'], $a['orders_30d'], $a['products_on_sale'], $b['mer_id']];
            }
            if ($tab === 'new') {
                return [$b['new_products_30d'], $b['products_on_sale'], $b['qty_30d'], $a['mer_id']]
                    <=> [$a['new_products_30d'], $a['products_on_sale'], $a['qty_30d'], $b['mer_id']];
            }
            // overall：综合分 → 销量 → 在售款数 → mer_id
            return [$b['score'], $b['qty_30d'], $b['products_on_sale'], $a['mer_id']]
                <=> [$a['score'], $a['qty_30d'], $a['products_on_sale'], $b['mer_id']];
        });
        return $rows;
    }

    /** 读缓存；空/缺表 → 回退实时算 */
    private function loadRows(): array
    {
        $rows = [];
        try {
            $rows = Db::name(self::TABLE)->select()->toArray();
        } catch (\Throwable $e) {
            if (!$this->isMissingTable($e)) throw $e;
        }

        if (!$rows) {
            return [$this->compute(), false, date('Y-m-d H:i:s')];
        }

        $computedAt = '';
        foreach ($rows as &$row) {
            $row['mer_id'] = (int)$row['mer_id'];
            $row['rank_no'] = (int)$row['rank_no'];
            $row['products_on_sale'] = (int)$row['products_on_sale'];
            $row['orders_30d'] = (int)$row['orders_30d'];
            $row['qty_30d'] = (int)$row['qty_30d'];
            $row['new_products_30d'] = (int)$row['new_products_30d'];
            $row['score'] = (float)$row['score'];
            $row['score_sales'] = (float)$row['score_sales'];
            $row['score_products'] = (float)$row['score_products'];
            $row['score_new'] = (float)$row['score_new'];
            $computedAt = max($computedAt, (string)($row['computed_at'] ?? ''));
            unset($row['computed_at']);
        }
        unset($row);

        return [array_values($rows), true, $computedAt];
    }

    /** 建表 SQL 还没执行时（42S02 / doesn't exist）走回退，不当故障抛 */
    private function isMissingTable(\Throwable $e): bool
    {
        $msg = $e->getMessage();
        return stripos($msg, '42S02') !== false || stripos($msg, "doesn't exist") !== false;
    }

    /** 本批「近 30 天有成交」的商户数（data_ready 判定用） */
    private function countSalesMerchants(array $rows): int
    {
        $n = 0;
        foreach ($rows as $row) {
            if ((int)$row['qty_30d'] > 0) $n++;
        }
        return $n;
    }

    /** 补齐品牌展示字段（brand_* 未回填时退回 mer_name/mer_avatar/mer_keyword） */
    private function decorate(array $rows): array
    {
        if (!$rows) return [];

        $ids = array_column($rows, 'mer_id');
        $mers = $this->merchantRows($ids);

        $certLevel = Db::name('meishida_merchant_ext')->whereIn('mer_id', $ids)->column('cert_level', 'mer_id');
        $passedCert = array_flip(array_map('intval', Db::name('meishida_merchant_cert')
            ->whereIn('mer_id', $ids)->where('status', 1)->column('mer_id')));

        $out = [];
        foreach ($rows as $row) {
            $mid = (int)$row['mer_id'];
            $mer = $mers[$mid] ?? [];

            $brandName = trim((string)($mer['brand_name'] ?? ''));
            if ($brandName === '') $brandName = (string)($mer['mer_name'] ?? '');
            $brandLogo = trim((string)($mer['brand_logo'] ?? ''));
            if ($brandLogo === '') $brandLogo = (string)($mer['mer_avatar'] ?? '');
            $brandIntro = trim((string)($mer['brand_intro'] ?? ''));
            if ($brandIntro === '') $brandIntro = (string)($mer['mer_keyword'] ?? '');

            $authorized = (int)($certLevel[$mid] ?? 0) >= self::AUTHORIZED_CERT_LEVEL || isset($passedCert[$mid]);

            $out[] = [
                'mer_id' => $mid,
                'brand_name' => $brandName,
                'brand_logo' => $brandLogo,
                'brand_intro' => $brandIntro,
                'rank_no' => (int)$row['rank_no'],
                'score' => round((float)$row['score'], 2),
                'products_on_sale' => (int)$row['products_on_sale'],
                'orders_30d' => (int)$row['orders_30d'],
                'qty_30d' => (int)$row['qty_30d'],
                'is_authorized' => $authorized ? 1 : 0,
                // 契约外的补充字段（新锐榜文案「30 天上新 N 款」要用）
                'new_products_30d' => (int)$row['new_products_30d'],
            ];
        }
        return $out;
    }

    /** 商户展示字段；品牌三字段的迁移 SQL 未执行时降级取旧字段（接口不 500） */
    private function merchantRows(array $ids): array
    {
        try {
            $rows = Db::name('merchant')->whereIn('mer_id', $ids)
                ->field('mer_id,mer_name,mer_avatar,mer_keyword,brand_name,brand_logo,brand_intro')
                ->select()->toArray();
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'Unknown column') === false) throw $e;
            $rows = Db::name('merchant')->whereIn('mer_id', $ids)
                ->field('mer_id,mer_name,mer_avatar,mer_keyword')
                ->select()->toArray();
            foreach ($rows as &$row) {
                $row['brand_name'] = '';
                $row['brand_logo'] = '';
                $row['brand_intro'] = '';
            }
            unset($row);
        }

        $map = [];
        foreach ($rows as $row) $map[(int)$row['mer_id']] = $row;
        return $map;
    }
}
