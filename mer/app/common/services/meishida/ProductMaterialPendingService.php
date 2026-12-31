<?php
// +----------------------------------------------------------------------
// | 每食达 · 在售商品「资料变更」待审区（双轨：旧值对外 / 新值待审）M1
// +----------------------------------------------------------------------
// | 目标口径（老板 2026-12-19）：在售商品改资料 → 需要重新审核，且
// |   ① 商品不下架（is_show / status / spu.status 一律不动）
// |   ② 审核期间买家继续看到「当前已通过」的旧信息
// |   ③ 审核通过 → 新值一次性生效；审核驳回 → 丢弃新值，商品照旧在售
// |
// | 实现原理（不加新表，只在 eb_meishida_product_ext 加两列）：
// |   · 资料类字段的新值不写主表，序列化进 ext.pending_payload（JSON）；
// |     主表保持旧值 → C 端（detail / spu list）天然只读旧值，一行 C 端代码都不用改。
// |   · ext.audit_status=1（待审）+ submit_time，复用现有待办/待审列表与审核台。
// |   · 审核通过时 apply()：把 pending_payload 合并进主表/ext/spu/详情，清空 pending。
// |   · 审核驳回时 discard()：清空 pending，audit_status 回 3（仍是在售），只记 reject_reason。
// |
// | 幂等与并发：
// |   · 待审区是「一商品一行一列」——无论提交多少次，只可能有一份 pending，天然不会双份；
// |   · apply()/discard() 先对 ext 行 SELECT ... FOR UPDATE（调用方须在事务内），
// |     再加锁后重读；pending 为空 → 直接返回 []（重复审核 = 空操作，不会二次生效）；
// |   · apply() 只写白名单列，不触碰 is_show / status / mer_status / is_used。
// |
// | 兼容：读不到 pending_payload 列（未跑 DDL）时 supported()=false，
// |       所有写入口自动退回旧逻辑；DDL 与代码可分两步上线。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class ProductMaterialPendingService
{
    const AUDIT_APPROVED = 3;
    const AUDIT_PENDING  = 1;

    const EXT_TABLE     = 'meishida_product_ext';
    const PRODUCT_TABLE = 'store_product';
    const CONTENT_TABLE = 'store_product_content';

    /** 允许进「待审区」的主表列（必须在 eb_store_product 上真实存在） */
    const PRODUCT_COLUMNS = [
        'store_name', 'store_info', 'unit_name', 'cate_id', 'image', 'slider_image',
        'bar_code', 'keyword', 'delivery_way', 'delivery_free', 'temp_id', 'cate_code',
        // PC /m6/api/product/save 白名单里的「面价协商」展示字段（material=true，必须一起进待审区，
        // 否则会被原样写进主表 → 未审核内容直接对外）
        'is_price_negotiable', 'price_negotiable_text',
    ];

    /**
     * 「图片类」即时生效列（老板 2026-12-20 13:35 拍板：主图/图集不用平台审核）。
     *
     * 口径：主图 `image` 与图集 `slider_image` 在售商品改了也**直接写主表 + 同步 SPU**，
     * 不生成 pending、不进审核队列；其余资料字段（store_name / cate_id / 五段文案 / 合规 /
     * 配送方式 / 规格结构）仍走双轨待审。
     *
     * 实现注意：
     *  · 这两个列**仍然保留在 PRODUCT_COLUMNS 里** —— 因为 pick()/apply() 还要能识别**历史遗留**
     *    的 pending（本单实施前已入库的 22 条在售待审里就有 image/slider_image），
     *    否则 load() 会把它们静默丢掉 → 数据静默消失，比不生效更糟；
     *  · 判断「要不要进待审」的唯一入口是 isMaterialField()，它对本清单返回 false。
     */
    const IMMEDIATE_COLUMNS = ['image', 'slider_image'];

    /** 允许进「待审区」的合规扩展列（eb_meishida_product_ext） */
    const EXT_COLUMNS = [
        'variety', 'brand_name', 'standard_no', 'shelf_life', 'storage_temp', 'exec_standard',
        'glaze_rate', 'box_spec', 'net_content', 'origin', 'producer', 'license_no',
        'packaging_image', 'import_docs', 'custom_specs', 'is_import',
        // 小程序链资料字段（旧 /mer 编辑链写入的同表列）
        'video_cover', 'product_advantage', 'fit_store', 'recommend_way',
    ];

    /** 非列字段：详情富文本走内容表（小程序链明确提交 content_text 时才有） */
    const CONTENT_KEY = 'content_html';

    /**
     * 「供货价」待审键（2026-12-20 P0：供货价 = eb_store_product.cost = 分润/毛利基数）。
     * · COST_KEY     商品级供货价（= eb_store_product.cost；多规格时等于各 SKU 最低供货价）
     * · SKU_COST_KEY SKU 级供货价（JSON：{"<unique>": 12.34}；分润计算 ProfitCalcRepository::skuCosts()
     *                读的就是 eb_store_product_attr_value.cost，所以必须逐 SKU 留旧值，只改主表没用）
     * 两者都不进 PRODUCT_COLUMNS：apply/diff 需要按「每规格一行」并排展示与逐行落库，走独立分支。
     */
    const COST_KEY     = 'cost';
    const SKU_COST_KEY = 'sku_cost';

    /** 主表里需要同步到 eb_store_spu 的列（C 端列表/搜索真源） */
    const SPU_SYNC_COLUMNS = ['store_name', 'image', 'price', 'ot_price', 'keyword', 'temp_id', 'sort'];

    /** 审核台展示用中文字段名 */
    const FIELD_LABELS = [
        'store_name' => '商品名称', 'store_info' => '商品简介', 'unit_name' => '销售单位',
        'cate_id' => '商品分类', 'cate_code' => '分类编码', 'image' => '主图',
        'slider_image' => '轮播图', 'bar_code' => '条形码(69码)', 'keyword' => '搜索关键词',
        'delivery_way' => '配送方式', 'delivery_free' => '包邮', 'temp_id' => '运费模板',
        'variety' => '品种', 'brand_name' => '品牌', 'standard_no' => '执行标准号',
        'shelf_life' => '保质期', 'storage_temp' => '贮存条件', 'exec_standard' => '执行标准',
        'glaze_rate' => '挂冰率', 'box_spec' => '箱规', 'net_content' => '净含量',
        'origin' => '产地', 'producer' => '生产商', 'license_no' => '生产许可证号',
        'packaging_image' => '包装图', 'import_docs' => '进口单证', 'custom_specs' => '自定义规格',
        'is_import' => '是否进口', self::CONTENT_KEY => '商品详情',
        'video_cover' => '视频封面', 'product_advantage' => '产品优势',
        'fit_store' => '适合门店', 'recommend_way' => '推荐做法',
        self::COST_KEY => '供货价', self::SKU_COST_KEY => '供货价（规格）',
    ];

    /** @var bool|null 当前库是否已加 pending 列（null=未知） */
    private static $hasColumn = null;

    /** 该库是否具备 pending 列（未跑 DDL 时全链路降级为「不支持」） */
    public static function supported(): bool
    {
        if (self::$hasColumn !== null) {
            return self::$hasColumn;
        }
        try {
            $row = Db::query("SHOW COLUMNS FROM `eb_meishida_product_ext` LIKE 'pending_payload'");
            self::$hasColumn = !empty($row);
        } catch (\Throwable $e) {
            self::$hasColumn = false;
            Log::warning('ProductMaterialPendingService::supported fail: ' . $e->getMessage());
        }
        return self::$hasColumn;
    }

    /** 只保留白名单里的资料字段（防止把交易/未知字段塞进待审区） */
    public static function pick(array $values): array
    {
        $out = [];
        foreach ($values as $k => $v) {
            // 2026-12-20 热修：商户端表单把配送方式传成数组，必须在此收敛成主表列格式（1,3），
            // 否则数组会一路进待审区/差异展示并被 (string) 强转 → Array to string conversion（提交 500）。
            if ($k === 'delivery_way' && is_array($v)) {
                $v = implode(',', array_values(array_unique(array_map('intval', $v))));
            }
            if (self::isCostField((string)$k)) {
                $out[$k] = $v;
                continue;
            }
            if (in_array($k, self::PRODUCT_COLUMNS, true)
                || in_array($k, self::EXT_COLUMNS, true)
                || $k === self::CONTENT_KEY) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** 是否「供货价」专用键（交易字段，但按老板口径修改需平台审核） */
    public static function isCostField(string $field): bool
    {
        return $field === self::COST_KEY || $field === self::SKU_COST_KEY;
    }

    /**
     * 归一化供货价待审载荷（供写入口调用，避免把 0/负数/脏数据塞进待审区）。
     *
     * @param mixed $productCost 商品级新供货价（null=本次不改）
     * @param array $skuCosts    SKU 级新供货价：unique|value_id => cost
     * @return array{cost?:float, sku_cost?:array<string,float>}
     */
    public static function normalizeCostPayload($productCost, array $skuCosts = []): array
    {
        $out = [];
        if ($productCost !== null && is_numeric($productCost)) {
            $n = round((float)$productCost, 2);
            if ($n > 0) $out[self::COST_KEY] = $n;
        }
        $clean = [];
        foreach ($skuCosts as $key => $v) {
            if (!is_numeric($v)) continue;
            $n = round((float)$v, 2);
            if ($n <= 0) continue;
            $clean[(string)$key] = $n;
        }
        if ($clean) $out[self::SKU_COST_KEY] = $clean;
        return $out;
    }

    /**
     * 审核通过闸门用：把「待审的新供货价」取出来，让通过校验按**新值**判断（而不是旧值）。
     * 场景：①历史缺供货价的在售商品补录（旧值 0 会被成本闸门拦死）；②新供货价高于售价 → 负毛利需平台确认。
     *
     * @return array{product:?float, sku:array<string,float>}
     */
    public static function costOverride(int $productId): array
    {
        $pending = self::load($productId);
        $out = ['product' => null, 'sku' => []];
        if (isset($pending[self::COST_KEY]) && is_numeric($pending[self::COST_KEY])) {
            $out['product'] = round((float)$pending[self::COST_KEY], 2);
        }
        if (isset($pending[self::SKU_COST_KEY]) && is_array($pending[self::SKU_COST_KEY])) {
            foreach ($pending[self::SKU_COST_KEY] as $k => $v) {
                if (is_numeric($v)) $out['sku'][(string)$k] = round((float)$v, 2);
            }
        }
        return $out;
    }

    /**
     * 「这次改供货价要不要平台审核」的唯一判定（2026-12-20 G8 定稿）。
     *
     * 老板口径：**所有商户修改供货价都需要平台审核**（不再区分在售/已下架）。
     * 落地边界（lead 确认）：草稿/待审/驳回**且未上架**的商品还没有"对外生效的已审核版本"，
     * 改供货价直接写库，随首次/再次提交审核一起审，不做双重审核；
     * 一旦商品有生效版本（`is_show=1` 在售，或 `audit_status=3` 已通过），改供货价一律进待审区。
     */
    public static function costReviewRequired(int $auditStatus, int $isShow): bool
    {
        return $isShow === 1 || $auditStatus === self::AUDIT_APPROVED;
    }

    /**
     * 列表/详情用「待审供货价」摘要（前端 `pendingCostOfRow` 认这个形状）。
     *
     * 形状（与审核台 `cost_impact` 同源，前端两种读法都兼容）：
     * {
     *   "has_cost_pending": 1,
     *   "cost_pending": { "old": 170.0|null, "new": 175.0, "delta": 5.0, "old_is_null": 0|1 },
     *   "pending_time": "2026-12-20 09:xx:xx",
     *   "sku_diff": [ {value_id, sku, old, new, delta} ]
     * }
     * 无待审 → null（不返回空对象冒充，前端据此不显示"审核中"标签）。
     *
     * @param array|null $product eb_store_product 行（可省，省则现查）
     */
    public static function pendingCostOf(int $productId, ?array $product = null): ?array
    {
        $pending = self::load($productId);
        if (!isset($pending[self::COST_KEY]) && empty($pending[self::SKU_COST_KEY])) {
            return null;
        }
        $p = $product ?: (Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->find() ?: []);
        $impact = self::costImpact($productId);
        $old = round((float)($p['cost'] ?? 0), 2);
        $new = round((float)($impact['cost_pending']['new'] ?? 0), 2);
        if ($new <= 0) {
            return null;
        }
        return [
            'has_cost_pending' => 1,
            'cost_pending'     => [
                // old <= 0 视为「历史未录」→ 给 null（前端显示「未录」而不是 ¥0.00）
                'old'         => $old > 0 ? $old : null,
                'new'         => $new,
                'delta'       => round($new - $old, 2),
                'old_is_null' => $old > 0 ? 0 : 1,
            ],
            'pending_time'     => (string)Db::name(self::EXT_TABLE)->where('product_id', $productId)->value('pending_time'),
            // 待审基线摘要（编辑页加载时下发、保存时回传 cost_pending_ack；不一致 = 待审已被他人更新，不得撤销）
            'pending_ack'      => self::ackOf($pending),
            'sku_diff'         => $impact['sku_diff'],
            'note'             => (string)($impact['note'] ?? ''),
            'settle_note'      => (string)($impact['settle_note'] ?? ''),
        ];
    }

    /** 待审区基线摘要（编辑页加载时下发、保存时回传；不一致 = 待审已被他人更新，不得撤销） */
    public static function ackOf(array $pending): string
    {
        return $pending ? md5(json_encode($pending, JSON_UNESCAPED_UNICODE)) : '';
    }

    /**
     * 商品列表批量取「待审供货价」（1 次查询，避免 N+1）。
     *
     * @param int[] $productIds
     * @return array<int,array{new:float,pending_time:string}> pid => 摘要（仅新值；旧值由列表行自带 cost 组合）
     */
    public static function pendingCostMap(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (!$ids || !self::supported()) {
            return [];
        }
        $rows = Db::name(self::EXT_TABLE)->whereIn('product_id', $ids)
            ->field('product_id,pending_payload,pending_time')->select()->toArray();
        $map = [];
        foreach ($rows as $r) {
            $raw = (string)($r['pending_payload'] ?? '');
            if (trim($raw) === '') continue;
            $data = json_decode($raw, true);
            if (!is_array($data)) continue;
            $pid = (int)$r['product_id'];
            $impact = self::costImpact($pid);
            if ((int)($impact['has_cost'] ?? 0) !== 1) continue;
            $new = round((float)($impact['cost_pending']['new'] ?? 0), 2);
            if ($new <= 0) continue;
            $map[$pid] = [
                'new'          => $new,
                'pending_time' => (string)($r['pending_time'] ?? ''),
                'sku_diff'     => $impact['sku_diff'],
            ];
        }
        return $map;
    }

    /**
     * 审核台「供货价变更」影响块（前端据此显示醒目提示：会改变分润基数）。
     *
     * @return array{has_cost:0|1,cost_pending:array,sku_diff:array,negative_profit:array,note:string,settle_note:string}
     */
    public static function costImpact(int $productId): array
    {
        $pending = self::load($productId);
        $hasCost = isset($pending[self::COST_KEY]) || !empty($pending[self::SKU_COST_KEY]);
        if (!$hasCost) {
            return [
                'has_cost' => 0, 'cost_pending' => [], 'sku_diff' => [],
                'negative_profit' => [], 'note' => '', 'settle_note' => '',
            ];
        }
        $p = Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->find() ?: [];
        $rows = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->field('value_id,unique,sku,price,cost,is_show')->select()->toArray();
        $byUnique = [];
        $byId = [];
        $bySku = [];
        foreach ($rows as $r) {
            $byUnique[(string)$r['unique']] = $r;
            $byId[(int)$r['value_id']] = $r;
            $bySku[(string)$r['sku']] = $r;
        }
        $oldProduct = round((float)($p['cost'] ?? 0), 2);
        $newProduct = isset($pending[self::COST_KEY])
            ? round((float)$pending[self::COST_KEY], 2)
            : $oldProduct;
        $skuDiff = [];
        $negative = [];
        $matchedNew = [];
        $skuCosts = is_array($pending[self::SKU_COST_KEY] ?? null) ? $pending[self::SKU_COST_KEY] : [];
        foreach ($skuCosts as $key => $newCost) {
            // 键优先按 SKU 展示串（写入口统一用它），其次 unique，最后 value_id
            $row = $bySku[(string)$key] ?? ($byUnique[(string)$key] ?? ($byId[(int)$key] ?? null));
            if (!$row) continue;
            $oldCost = round((float)$row['cost'], 2);
            $newCost = round((float)$newCost, 2);
            if ($newCost > 0) $matchedNew[(int)$row['value_id']] = $newCost;
            if (abs($newCost - $oldCost) < 0.0001) continue;
            $label = trim((string)($row['sku'] ?? '')) !== '' ? trim((string)$row['sku']) : '默认规格';
            $skuDiff[] = [
                'value_id' => (int)$row['value_id'],
                'sku'      => $label,
                'old'      => $oldCost,
                'new'      => $newCost,
                'delta'    => round($newCost - $oldCost, 2),
            ];
            $price = round((float)$row['price'], 2);
            if ($price > 0 && $newCost > $price) {
                $negative[] = ['sku' => $label, 'price' => $price, 'cost' => $newCost];
            }
        }
        // 商品级「待审新值」：
        //   · 有 sku_cost 待审 → = 全部规格供货价（未改规格取生效值，改了取待审值）的最低值，与 apply() 落主表同口径；
        //   · 只有商品级 cost 待审 → 取该值（$newProduct 初值）。
        if ($skuCosts) {
            $allNew = [];
            foreach ($rows as $r) {
                $vid = (int)$r['value_id'];
                $c = array_key_exists($vid, $matchedNew) ? $matchedNew[$vid] : round((float)$r['cost'], 2);
                if ($c > 0) $allNew[] = $c;
            }
            if ($allNew) {
                $newProduct = round(min($allNew), 2);
            }
        }
        return [
            'has_cost'        => 1,
            'cost_pending'    => [
                'old'   => $oldProduct,
                'new'   => $newProduct,
                'delta' => round($newProduct - $oldProduct, 2),
            ],
            'sku_diff'        => $skuDiff,
            'negative_profit' => $negative,
            'note'            => '供货价 = 平台分润与品牌毛利的计算基数，审核通过后立即按新值结算；审核期间仍按原供货价计算',
            'settle_note'     => '审核期间已下单/未结算订单的毛利与分润仍按原供货价计算；通过后新的计算结果才用新值',
        ];
    }

    /** 该字段是否属于「资料类」（应双轨）而不是「交易类」（应即时生效） */
    public static function isMaterialField(string $field): bool
    {
        // 2026-12-20 13:35：主图/图集免审、保存即生效 → 不算「资料变更」，不进待审区
        if (self::isImmediateField($field)) {
            return false;
        }
        return in_array($field, self::PRODUCT_COLUMNS, true)
            || in_array($field, self::EXT_COLUMNS, true)
            || $field === self::CONTENT_KEY;
    }

    /** 该字段是否属于「图片类即时生效」字段（主图 / 图集） */
    public static function isImmediateField(string $field): bool
    {
        return in_array($field, self::IMMEDIATE_COLUMNS, true);
    }

    /** 即时生效字段的中文名（前端 toast / 审计日志用） */
    public static function immediateLabel(string $field): string
    {
        return self::FIELD_LABELS[$field] ?? $field;
    }

    /**
     * 历史待审数据一次性「图片字段落地」：把 pending 里的 image / slider_image 写进主表 + 同步 SPU，
     * 并把这两个键从 pending 里摘掉（其它字段继续留在待审区等审）。
     *
     * 用途：本单上线前，在售商品改图被错误地判成「资料变更」进了待审区（生产 22 条）。
     *  · 线上兜底：部署后任何一次商户保存都会顺带清掉该商品的遗留图片 pending；
     *  · 批量：`sql/10-migrate-image-pending.sql`（带备份/回读/回滚）。
     *
     * @return array{applied:array<string,mixed>,kept:array<string,mixed>}
     *         applied = 本次真正落到主表的图片字段；kept = 清理后仍留在待审区的字段
     */
    public static function flushImmediate(int $productId): array
    {
        $out = ['applied' => [], 'kept' => []];
        if (!self::supported()) {
            return $out;
        }
        $pending = self::load($productId);
        if (!$pending) {
            return $out;
        }
        $immediate = [];
        foreach (self::IMMEDIATE_COLUMNS as $col) {
            if (array_key_exists($col, $pending)) {
                $immediate[$col] = $pending[$col];
                unset($pending[$col]);
            }
        }
        if (!$immediate) {
            return $out;
        }
        try {
            Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->where('is_del', 0)->update($immediate);
            self::syncSpu($productId, $immediate);
            self::write($productId, $pending);
            $out['applied'] = $immediate;
            $out['kept'] = $pending;
        } catch (\Throwable $e) {
            Log::error('ProductMaterialPending flushImmediate fail pid=' . $productId . ' ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * 主表列 → eb_store_spu 同步（C 端列表/搜索真源）。
     * 只同步 SPU_SYNC_COLUMNS 白名单内的列；spu 表缺列/更新失败只记日志，不抛出。
     */
    private static function syncSpu(int $productId, array $productCols): void
    {
        $spuCols = [];
        foreach (self::SPU_SYNC_COLUMNS as $k) {
            if (array_key_exists($k, $productCols)) {
                $spuCols[$k] = $productCols[$k];
            }
        }
        if (!$spuCols) {
            return;
        }
        try {
            Db::name('store_spu')->where('product_id', $productId)
                ->where('activity_id', 0)->where('product_type', 0)
                ->update($spuCols);
        } catch (\Throwable $e) {
            Log::error('ProductMaterialPending syncSpu fail pid=' . $productId . ' ' . $e->getMessage());
        }
    }

    /**
     * 对 ext 行加行锁（调用方必须在事务内；未在事务内时 MySQL 退化为语句级锁，不报错）。
     */
    public static function lock(int $productId): void
    {
        if (!self::supported()) {
            return;
        }
        try {
            // 用查询构造器加锁（raw SQL 不会补 eb_ 前缀，历史写法恒报表不存在 → 行锁形同虚设）；
            // 先锁商品行（必有），再锁扩展行 —— 首次保存时扩展行可能还不存在，只锁扩展行锁不到任何行
            Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->lock(true)->find();
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->lock(true)->find();
        } catch (\Throwable $e) {
            // fail-closed：拿不到锁不能继续 merge/write（否则并发保存互相覆盖/重复 insert）
            Log::warning('ProductMaterialPendingService::lock fail pid=' . $productId . ' ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * 读取并合并待审变更（同一商品多次提交 → 后一次覆盖前一次的同一字段，始终只有一份 pending）
     * @return array 合并后的完整待审字段集
     */
    public static function merge(int $productId, array $values): array
    {
        $values = self::pick($values);
        if (!$values || !self::supported()) {
            return [];
        }
        $current = self::load($productId);
        // 2026-12-31：sku_cost 按规格键逐项合并（不能顶层 array_merge 整块覆盖：
        // 旧端/部分提交只带了部分规格时，会把其它规格的待审供货价静默清掉）
        if (isset($values[self::SKU_COST_KEY]) && is_array($values[self::SKU_COST_KEY])
            && isset($current[self::SKU_COST_KEY]) && is_array($current[self::SKU_COST_KEY])) {
            // 逐键赋值：array_merge 会把「100」「750」这类纯数字规格名键重排成 0、1…（待审键失配 → apply 找不到规格）
            $skuMerged = $current[self::SKU_COST_KEY];
            foreach ($values[self::SKU_COST_KEY] as $k => $v) {
                $skuMerged[$k] = $v;
            }
            $values[self::SKU_COST_KEY] = $skuMerged;
        }
        $merged = array_merge($current, $values);
        self::write($productId, $merged);
        return $merged;
    }

    /** 覆盖写待审区（内部用） */
    private static function write(int $productId, array $payload): bool
    {
        $row = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        $data = [
            'pending_payload' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'pending_time'    => $payload ? date('Y-m-d H:i:s') : null,
        ];
        if ($row) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($data);
            return true;
        }
        Db::name(self::EXT_TABLE)->insert(array_merge($data, ['product_id' => $productId]));
        return true;
    }

    /** @return array 当前待审字段集（无则空数组） */
    public static function load(int $productId): array
    {
        if (!self::supported()) {
            return [];
        }
        $raw = Db::name(self::EXT_TABLE)->where('product_id', $productId)->value('pending_payload');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? self::pick($data) : [];
    }

    public static function has(int $productId): bool
    {
        return !empty(self::load($productId));
    }

    /** 清空待审区；返回被丢弃前的字段集（用于日志/通知） */
    public static function discard(int $productId): array
    {
        if (!self::supported()) {
            return [];
        }
        if (!self::has($productId)) {
            return [];
        }
        $before = self::load($productId);
        self::write($productId, []);
        return $before;
    }

    /**
     * 从待审区里摘掉指定字段（其余字段原样保留），返回真正被摘掉的字段。
     *
     * 用途：主图/图集改为「免审即时生效」后，若某商品的**历史 pending 里还残留** image/slider_image，
     * 而商户这次又改了图（新值已直接写主表），必须把 pending 里的旧图片键摘掉——
     * 否则该商品日后「审核通过」时 apply() 会用待审区里那份过期图片覆盖掉商户刚改的新图。
     */
    public static function dropFields(int $productId, array $fields): array
    {
        if (!$fields || !self::supported()) {
            return [];
        }
        $pending = self::load($productId);
        if (!$pending) {
            return [];
        }
        $dropped = [];
        foreach ($fields as $f) {
            $f = (string)$f;
            if (array_key_exists($f, $pending)) {
                unset($pending[$f]);
                $dropped[] = $f;
            }
        }
        if ($dropped) {
            self::write($productId, $pending);
        }
        return $dropped;
    }

    /**
     * 2026-12-31：编辑页把某个规格的供货价改回「当前生效价」保存 = 撤销该规格的待审供货价。
     * 只动待审区里的 sku_cost / cost 键，其余字段原样保留；返回剩余待审字段集（空数组 = 待审区已清空）。
     *
     * @param string[] $skuKeys         要撤销的 sku_cost 键（与 costImpact/apply 同键）
     * @param bool     $dropProductCost 是否一并撤销商品级 cost 待审
     * @return array 剩余待审字段集（空数组 = 已清空；调用方据此决定是否把审核态复位「已通过」）
     */
    public static function dropCostEntries(int $productId, array $skuKeys, bool $dropProductCost = false): array
    {
        if (!self::supported()) {
            return [];
        }
        $pending = self::load($productId);
        if (!$pending) {
            return [];
        }
        if (!empty($pending[self::SKU_COST_KEY]) && is_array($pending[self::SKU_COST_KEY])) {
            foreach ($skuKeys as $k) {
                unset($pending[self::SKU_COST_KEY][(string)$k]);
            }
            if (empty($pending[self::SKU_COST_KEY])) {
                unset($pending[self::SKU_COST_KEY]);
            }
        }
        if ($dropProductCost) {
            unset($pending[self::COST_KEY]);
        }
        self::write($productId, $pending);
        return $pending;
    }

    /**
     * 审核通过：把待审值一次性合并进主表 + 合规扩展 + SPU + 详情，然后清空待审区。
     * 幂等：pending 为空时直接返回 []（重复通过 / 首次上架都不会重复执行）。
     * 调用方负责事务；本方法内部先 take lock 再重读，并发审核见注释②。
     *
     * @return array 实际生效的字段集（空数组 = 本次不是「带待审变更的复审」）
     */
    public static function apply(int $productId): array
    {
        if (!self::supported()) {
            return [];
        }
        self::lock($productId);
        $pending = self::load($productId);
        if (!$pending) {
            return [];
        }

        $productCols = [];
        $extCols = [];
        $contentHtml = null;
        $productCost = null;
        $skuCosts = [];
        foreach ($pending as $k => $v) {
            if ($k === self::COST_KEY) {
                if (is_numeric($v)) $productCost = round((float)$v, 2);
            } elseif ($k === self::SKU_COST_KEY) {
                if (is_array($v)) {
                    foreach ($v as $sk => $sv) {
                        if (is_numeric($sv)) $skuCosts[(string)$sk] = round((float)$sv, 2);
                    }
                }
            } elseif ($k === self::CONTENT_KEY) {
                $contentHtml = (string)$v;
            } elseif (in_array($k, self::PRODUCT_COLUMNS, true)) {
                $productCols[$k] = $v;
            } elseif (in_array($k, self::EXT_COLUMNS, true)) {
                $extCols[$k] = $v;
            }
        }

        // 供货价：SKU 级逐行落库（分润真源），主表 cost 取「本次新 SKU 供货价的最低值」（与仓储口径一致）
        if ($skuCosts) {
            $skuRows = Db::name('store_product_attr_value')->where('product_id', $productId)
                ->field('value_id,unique,sku')->select()->toArray();
            $byUnique = [];
            $byId = [];
            $bySku = [];
            foreach ($skuRows as $r) {
                $byUnique[(string)$r['unique']] = (int)$r['value_id'];
                $byId[(int)$r['value_id']] = (int)$r['value_id'];
                $bySku[(string)$r['sku']] = (int)$r['value_id'];
            }
            $applied = [];
            $missingKeys = [];
            foreach ($skuCosts as $key => $cost) {
                $k = (string)$key;
                // 键优先按 SKU 展示串（PC/小程序两条链都能稳定给出），其次 unique，最后 value_id
                $vid = $bySku[$k] ?? ($byUnique[$k] ?? ($byId[(int)$k] ?? 0));
                if ($vid <= 0) {
                    $missingKeys[] = $k;
                    continue;
                }
                Db::name('store_product_attr_value')->where('product_id', $productId)->where('value_id', $vid)
                    ->update(['cost' => $cost]);
                $applied[] = $cost;
            }
            if ($missingKeys) {
                // fail-closed：有规格对不上就中止本次通过（调用方事务回滚、待审保留），
                // 不能跳过该规格再清空待审 → 否则调价静默丢失却提示「新信息已生效」
                Log::warning('ProductMaterialPending apply sku cost: sku not found pid=' . $productId . ' keys=' . implode('|', $missingKeys));
                throw new \think\exception\ValidateException('待审供货价中有规格已不存在（' . implode('、', $missingKeys) . '），本次审核未生效；请驳回后让商家重新提交');
            }
            if ($applied) {
                // 主表 cost = 该商品全部 SKU 供货价的最低值（含本次未改的规格），不能只按本次写入的 SKU 取 min
                $allCosts = Db::name('store_product_attr_value')->where('product_id', $productId)->column('cost');
                $valid = [];
                foreach ($allCosts as $c) {
                    $c = round((float)$c, 2);
                    if ($c > 0) $valid[] = $c;
                }
                $productCost = $valid ? round(min($valid), 2) : min($applied);
            }
        }
        if ($productCost !== null) {
            $productCols[self::COST_KEY] = $productCost;
        }

        if ($productCols) {
            Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->where('is_del', 0)->update($productCols);
        }
        if ($extCols) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($extCols);
        }
        if ($contentHtml !== null) {
            self::writeContent($productId, $contentHtml);
        }

        // C 端列表/搜索真源在 eb_store_spu：名称/图/价/关键词/运费模板必须同步，否则「详情新、列表旧」
        self::syncSpu($productId, $productCols);

        // 清空待审区（不触碰 audit_status —— 由调用方按审核结果置 3）
        self::write($productId, []);

        // 详情缓存按 product_id 清（审核台已有同类清理，这里兜一层）
        try {
            cache('_get_content_' . $productId, null);
            cache('_get_content' . $productId, null);
        } catch (\Throwable $e) {
        }

        return $pending;
    }

    /**
     * 2026-12-27：资料变更改为商户自行修改、保存即生效。
     * 把历史 pending 里的「资料类字段」立即落库生效，只把供货价（cost / sku_cost）留在待审区。
     * 不触碰 audit_status（调用方按剩余待审内容处理）。返回本次落地的字段集。
     */
    public static function applyMaterialOnly(int $productId): array
    {
        if (!self::supported()) {
            return [];
        }
        self::lock($productId);
        $pending = self::load($productId);
        if (!$pending) {
            return [];
        }
        $apply = [];
        $keep = [];
        foreach ($pending as $k => $v) {
            if ($k === self::COST_KEY || $k === self::SKU_COST_KEY) {
                $keep[$k] = $v;
            } else {
                $apply[$k] = $v;
            }
        }
        if (!$apply) {
            return [];
        }
        $productCols = [];
        $extCols = [];
        $contentHtml = null;
        foreach ($apply as $k => $v) {
            if ($k === self::CONTENT_KEY) {
                $contentHtml = (string)$v;
            } elseif (in_array($k, self::PRODUCT_COLUMNS, true)) {
                $productCols[$k] = $v;
            } elseif (in_array($k, self::EXT_COLUMNS, true)) {
                $extCols[$k] = $v;
            }
        }
        if ($productCols) {
            Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->where('is_del', 0)->update($productCols);
        }
        if ($extCols) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($extCols);
        }
        if ($contentHtml !== null) {
            self::writeContent($productId, $contentHtml);
        }
        self::syncSpu($productId, $productCols);
        self::write($productId, $keep);
        try {
            cache('_get_content_' . $productId, null);
            cache('_get_content' . $productId, null);
        } catch (\Throwable $e) {
        }
        return $apply;
    }

    /** 详情富文本落内容表（type=0 普通详情；与 ProductRepository::createContent 同口径） */
    private static function writeContent(int $productId, string $html): void
    {
        try {
            $row = Db::name(self::CONTENT_TABLE)->where('product_id', $productId)->where('type', 0)->find();
            if ($row) {
                Db::name(self::CONTENT_TABLE)->where('product_id', $productId)->where('type', 0)
                    ->update(['content' => $html]);
            } else {
                Db::name(self::CONTENT_TABLE)->insert([
                    'product_id' => $productId,
                    'type'       => 0,
                    'content'    => $html,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('ProductMaterialPending apply content fail pid=' . $productId . ' ' . $e->getMessage());
        }
    }

    /**
     * 给审核台/后台列表用：返回「待审新值 vs 当前在售旧值」的差异，供运营并排查看。
     * 不含未变更字段；富文本转纯文本比较，避免 HTML 噪音。
     * @return array<int,array{field:string,label:string,old:mixed,new:mixed,old_text:string,new_text:string}>
     */
    public static function diffForReview(int $productId): array
    {
        $pending = self::load($productId);
        if (!$pending) {
            return [];
        }
        $p = Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->find() ?: [];
        $e = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find() ?: [];
        $out = [];
        foreach ($pending as $k => $v) {
            // 2026-12-20 13:35：主图/图集已改「免审即时生效」，审核台不再把它们列为「待审变更」。
            // 历史遗留 pending 里的 image/slider_image 由 flushImmediate()/迁移 SQL 落地，不在这里展示。
            if (self::isImmediateField($k)) {
                continue;
            }
            if ($k === self::COST_KEY) {
                $old = round((float)($p['cost'] ?? 0), 2);
                $new = round((float)$v, 2);
                if (abs($new - $old) < 0.0001) continue;
                // 2026-12-31：有 sku_cost 待审时，apply()/costImpact() 一律按全部规格最低值派生主表 cost（忽略商品级 COST_KEY），
                // 商品级「旧→新」行不会按它生效 → 一律不展示，避免审核台出现与实际落库不一致的条目
                if (!empty($pending[self::SKU_COST_KEY]) && is_array($pending[self::SKU_COST_KEY])) {
                    continue;
                }
                $out[] = [
                    'field'    => $k,
                    'label'    => '供货价（商品）',
                    'old'      => $old,
                    'new'      => $new,
                    'old_text' => '¥' . number_format($old, 2, '.', ''),
                    'new_text' => '¥' . number_format($new, 2, '.', ''),
                    'money'    => 1,
                    'cost_impact' => 1,
                ];
                continue;
            }
            if ($k === self::SKU_COST_KEY) {
                $impact = self::costImpact($productId);
                foreach ($impact['sku_diff'] as $d) {
                    $out[] = [
                        'field'    => 'sku_cost.' . $d['value_id'],
                        'label'    => '供货价（' . $d['sku'] . '）',
                        'old'      => $d['old'],
                        'new'      => $d['new'],
                        'old_text' => '¥' . number_format($d['old'], 2, '.', ''),
                        'new_text' => '¥' . number_format($d['new'], 2, '.', ''),
                        'money'    => 1,
                        'cost_impact' => 1,
                    ];
                }
                continue;
            }
            if ($k === self::CONTENT_KEY) {
                $oldHtml = self::currentContent($productId);
                $oldText = self::htmlToText($oldHtml);
                $newText = self::htmlToText((string)$v);
                if ($oldText === $newText) {
                    continue;
                }
                $out[] = [
                    'field'    => $k,
                    'label'    => self::FIELD_LABELS[$k] ?? $k,
                    'old'      => $oldText,
                    'new'      => $newText,
                    'old_text' => $oldText,
                    'new_text' => $newText,
                ];
                continue;
            }
            $old = array_key_exists($k, $p) ? $p[$k] : ($e[$k] ?? null);
            $oldText = self::displayValue($k, $old);
            $newText = self::displayValue($k, $v);
            if ((string)$old === (string)$v && $oldText === $newText) {
                continue;
            }
            $out[] = [
                'field'    => $k,
                'label'    => self::FIELD_LABELS[$k] ?? $k,
                'old'      => $old,
                'new'      => $v,
                'old_text' => $oldText,
                'new_text' => $newText,
            ];
        }
        return $out;
    }

    /** 审核台摘要：待审字段数 + 字段中文名清单 */
    public static function summaryForReview(int $productId): array
    {
        $diff = self::diffForReview($productId);
        $costImpact = self::costImpact($productId);
        return [
            'has_pending'   => $diff ? 1 : 0,
            'pending_count' => count($diff),
            'pending_fields' => array_map(static function ($d) {
                return ['field' => $d['field'], 'label' => $d['label']];
            }, $diff),
            'pending_time'  => (string)Db::name(self::EXT_TABLE)->where('product_id', $productId)->value('pending_time'),
            'has_cost_pending' => (int)($costImpact['has_cost'] ?? 0),
            'cost_impact'      => $costImpact,
        ];
    }

    /**
     * 批量「待审变更」摘要（审核队列列表用，1 次查询，避免 N+1）。
     *
     * 与 summaryForReview() 同口径：只算**真正不同**的字段，且**排除主图/图集**（已改免审即时生效）。
     * 列表页据此显示「待审变更 N 项」标识；N=0 不出标识。
     *
     * @param array<int,array> $productRows 已查出的 eb_store_product 行（键含 product_id）
     * @param array<int,array> $extMap      product_id => eb_meishida_product_ext 行
     * @return array<int,array{has_pending:int,pending_count:int,pending_fields:array,pending_time:string,kept_online:int}>
     */
    public static function pendingMapForRows(array $productRows, array $extMap = []): array
    {
        $out = [];
        if (!$productRows || !self::supported()) {
            return $out;
        }
        $ids = [];
        $byId = [];
        foreach ($productRows as $r) {
            $pid = (int)($r['product_id'] ?? 0);
            if ($pid <= 0) continue;
            $ids[] = $pid;
            $byId[$pid] = $r;
        }
        if (!$ids) {
            return $out;
        }
        $rows = Db::name(self::EXT_TABLE)->whereIn('product_id', $ids)
            ->field('product_id,pending_payload,pending_time')->select()->toArray();
        $payloads = [];
        foreach ($rows as $r) {
            $raw = (string)($r['pending_payload'] ?? '');
            if (trim($raw) === '') continue;
            $data = json_decode($raw, true);
            if (!is_array($data)) continue;
            $payloads[(int)$r['product_id']] = [
                'pending' => self::pick($data),
                'time'    => (string)($r['pending_time'] ?? ''),
            ];
        }
        // 详情富文本要按「纯文本」比对才能与 diffForReview() 同口径（否则会把「整表单快照里同值的详情」算成一条变更）
        $contents = [];
        if ($payloads) {
            try {
                $crows = Db::name(self::CONTENT_TABLE)->whereIn('product_id', array_keys($payloads))
                    ->where('type', 0)->field('product_id,content')->select()->toArray();
                foreach ($crows as $c) {
                    $contents[(int)$c['product_id']] = (string)($c['content'] ?? '');
                }
            } catch (\Throwable $e) {
                // 读不到内容表 → 退化为「有待审详情即算一项」（宁可多一条，不静默少一条）
            }
        }
        foreach ($ids as $pid) {
            $base = [
                'has_pending' => 0, 'pending_count' => 0, 'pending_fields' => [],
                'pending_time' => '', 'kept_online' => (int)($byId[$pid]['is_show'] ?? 0) === 1 ? 1 : 0,
            ];
            if (!isset($payloads[$pid])) {
                $out[$pid] = $base;
                continue;
            }
            $p = $byId[$pid];
            $e = $extMap[$pid] ?? [];
            $fields = [];
            foreach ($payloads[$pid]['pending'] as $k => $v) {
                if (self::isImmediateField($k)) {
                    continue;
                }
                // 供货价：商品级与主表 cost 比；SKU 级取待审最低值与主表 cost 比（逐 SKU 精确对比留给详情页）
                if ($k === self::COST_KEY) {
                    // 2026-12-31：同时有 sku_cost 待审时商品级 cost 为派生冗余（与详情 diffForReview 同口径，不重复计数）
                    if (!empty($payloads[$pid]['pending'][self::SKU_COST_KEY]) && is_array($payloads[$pid]['pending'][self::SKU_COST_KEY])) {
                        continue;
                    }
                    $old = round((float)($p['cost'] ?? 0), 2);
                    if (is_numeric($v) && abs(round((float)$v, 2) - $old) >= 0.0001) {
                        $fields[] = ['field' => $k, 'label' => self::FIELD_LABELS[$k] ?? $k];
                    }
                    continue;
                }
                if ($k === self::SKU_COST_KEY) {
                    if (!is_array($v) || !$v) {
                        continue;
                    }
                    $old = round((float)($p['cost'] ?? 0), 2);
                    $vals = array_filter(array_map(static fn($x) => is_numeric($x) ? round((float)$x, 2) : null, $v), static fn($x) => $x !== null);
                    if ($vals && abs(min($vals) - $old) >= 0.0001) {
                        $fields[] = ['field' => $k, 'label' => self::FIELD_LABELS[$k] ?? $k];
                    }
                    continue;
                }
                if ($k === self::CONTENT_KEY) {
                    $oldText = self::htmlToText((string)($contents[$pid] ?? ''));
                    $newText = self::htmlToText((string)$v);
                    if ($oldText === $newText) {
                        continue;
                    }
                    $fields[] = ['field' => $k, 'label' => self::FIELD_LABELS[$k] ?? $k];
                    continue;
                }
                $old = array_key_exists($k, $p) ? $p[$k] : ($e[$k] ?? null);
                $oldText = self::displayValue($k, $old);
                $newText = self::displayValue($k, $v);
                if ((string)$old === (string)$v && $oldText === $newText) {
                    continue;
                }
                $fields[] = ['field' => $k, 'label' => self::FIELD_LABELS[$k] ?? $k];
            }
            $out[$pid] = array_merge($base, [
                'has_pending'    => $fields ? 1 : 0,
                'pending_count'  => count($fields),
                'pending_fields' => $fields,
                'pending_time'   => $payloads[$pid]['time'],
            ]);
        }
        return $out;
    }

    private static function currentContent(int $productId): string
    {
        try {
            $raw = Db::name(self::CONTENT_TABLE)->where('product_id', $productId)->where('type', 0)->value('content');
            return is_string($raw) ? $raw : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function displayValue(string $field, $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '是' : '否';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        if ($field === 'is_import') {
            return (int)$value === 1 ? '是' : '否';
        }
        // 2026-12-20 配送方式：库里存 '1,3'，审核台并排看要能看懂 → 显示「到店自提、同城配送」
        if ($field === 'delivery_way') {
            return MerchantLocalDeliveryService::text($value);
        }
        return (string)$value;
    }

    private static function htmlToText(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $text = preg_replace('#<br\s*/?>#i', "\n", $html);
        $text = preg_replace('#</p\s*>#i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return implode("\n", $lines);
    }
}
