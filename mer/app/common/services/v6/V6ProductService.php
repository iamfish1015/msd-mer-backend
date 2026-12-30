<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 商品 BFF（商品库列表 / 审核队列 / 审核详情 / 商户本店列表）
// +----------------------------------------------------------------------
// | 真源：
// |   eb_store_product            主表（名称/编码/分类/商户/售价/成本/库存/状态/议价）
// |   eb_meishida_product_ext     质量分 quality_score、审核状态 audit_status、合规字段、价格风险
// |   eb_store_product_attr(_value) SKU 表
// |   eb_product_tier_price       阶梯/客户类型档位价（808 行）
// |   eb_meishida_price_tier      档位浮动规则（上浮/下调）
// |   eb_store_category           分类
// | 成本/毛利：成本 <=0 视为「未录成本」→ 成本/毛利 null + degraded，禁止按 0 成本算 100% 毛利。
// | 缺数据：null + degraded[]；手机号等 PII 一律脱敏。
// | 一致性（2026-12-18 P1 修复）：
// |   · 审核态唯一真源 = eb_meishida_product_ext.audit_status（0 草稿 / 1 待审 / 2 驳回 / 3 通过）；
// |     eb_store_product.status 只表示「上架销售状态」，不得再拿来当审核态。
// |   · 审核队列 risk 条件全部下推 SQL（count 与 list 用同一条件，total 不再随 pageSize 变）。
// |   · 商品库页签与审核队列同源：pending=1 / rejected=2 / draft=0 / on_sale=3且在售 / off_shelf=3且非在售。
// |
// | 2026-12-21（分类筛选 + 在售口径 + 合计行，老板「一步到位」要求）：
// |   · 分类：cate_id/cate_ids（eb_store_category 树）+ cate_code/cate_codes（msd_cate_def 树），
// |     默认含全部后代（with_children=0 可退回精确匹配）→ 实现收敛在 V6CategoryFilter。
// |   · 在售：口径唯一真源 V6ProductCaliber（审核通过+已上架+有库存）；旧调用 status=1 自动同一口径，
// |     修掉「页签 82 / 点进去 108」。页签计数、列表筛选、分类树件数、商户在售数全部同源。
// |   · 合计：列表信封新增 summary（筛选后全量：库存/售价/货值/供货价/毛利，成本无权=null）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\TestDataIsolationService;
use app\common\services\meishida\SkuUnitService;
use think\facade\Db;

class V6ProductService
{
    /**
     * 合规字段（顺序即前端展示顺序：必填 2 项在前，其余选填在后）。
     *   required=true 只有 2 项：保质期 / 储存温度（2026-12-23 老板最终口径；包装图已改选填）；
     *     缺项统计（missingFields/missingDetails）、审核风险标签（missing_cert）与 SQL 下推只认 required=true，
     *     选填项缺失不阻塞提交、不进「缺资质/缺合规必填」统计、不出现问责文案。
     *   fallback：同义兜底字段（exec_standard ← standard_no）。生产库 628 条里只填 exec_standard 的有 80 条、
     *     只填 standard_no 的 0 条，所以「产品标准证号」按单字段判空会把这 80 条永远误报成没填。
     *   merged_into：该字段不单独出展示行（并在 fallback 所指字段的取值里兜底），避免商户在两个近似字段间猜。
     */
    public const COMPLIANCE_FIELDS = [
        'shelf_life' => ['label' => '保质期', 'required' => true,
            'hint' => '必填：如 12 个月', 'missing' => '没填保质期', 'fix' => '填保质期（如 12 个月）', 'impact' => '买家不敢下单、售后易纠纷'],
        'storage_temp' => ['label' => '储存温度', 'required' => true,
            'hint' => '必填：如 -18℃冷冻', 'missing' => '没填储存温度', 'fix' => '填储存温度（如 -18℃冷冻）', 'impact' => '冷链合规缺失'],
        'packaging_image' => ['label' => '包装图', 'required' => false,
            'hint' => '选填（建议上传含标签的正面图，通过率更高）'],
        'exec_standard' => ['label' => '执行标准 / 产品标准号', 'required' => false, 'fallback' => 'standard_no',
            'hint' => '选填：与产品标准号是同一件事，填一个即可'],
        'standard_no' => ['label' => '产品标准证号', 'required' => false, 'merged_into' => 'exec_standard',
            'hint' => '选填：与「执行标准」同义，任一有值即算已填（界面合并成一行显示）'],
        'producer' => ['label' => '生产商', 'required' => false, 'hint' => '选填：包装标签上的生产者名称'],
        'license_no' => ['label' => '生产许可证号', 'required' => false, 'hint' => '选填：包装上有就填 SC 编号'],
        'variety' => ['label' => '品种', 'required' => false, 'hint' => '选填：如 带鱼段/虾仁'],
        'brand_name' => ['label' => '品牌', 'required' => false, 'hint' => '选填：包装品牌名（无品牌可留空）'],
    ];

    /** 状态文案（eb_store_product.status / is_show） */
    public const STATUS_TEXT = [
        -2 => '已下架',
        -1 => '审核驳回',
        0 => '审核中',
        1 => '已通过',
    ];

    /** 审核态文案（唯一真源 eb_meishida_product_ext.audit_status） */
    public const AUDIT_STATUS_TEXT = [
        0 => '草稿',
        1 => '待审核',
        2 => '已驳回',
        3 => '已通过',
    ];

    /** audit_status 入参别名（页签名与数字都认；2026-12-19 M6 商户商品列表补齐） */
    public const AUDIT_STATUS_ALIAS = [
        'draft' => 0, '0' => 0,
        'pending' => 1, 'wait' => 1, 'auditing' => 1, '1' => 1,
        'rejected' => 2, 'refused' => 2, '2' => 2,
        'passed' => 3, 'approved' => 3, 'on_sale' => 3, '3' => 3,
    ];

    // ==================================================================
    // 2026-12-20 商品列表 8 项参数 / 审核页状态维度 · 常量
    // ==================================================================

    /** 库存筛选阈值（与前端 ProductList.vue 文案一致：有货 >10 / 库存紧张 1–10 / 缺货 0） */
    public const STOCK_LOW_MAX = 10;

    /** updated_within 取值归一（天；'old' = 30 天以前；兼容 d7/d7d/7d 三种写法） */
    public const UPDATED_WITHIN_ALIAS = [
        'd1' => 1, '1d' => 1,
        'd7' => 7, '7d' => 7,
        'd30' => 30, '30d' => 30,
    ];

    /** 审核队列状态维度（status；默认 1=待审核保持改造前行为；-1=全部） */
    public const AUDIT_QUEUE_STATUS_ALIAS = [
        '0' => 0, 'draft' => 0,
        '1' => 1, 'pending' => 1, 'wait' => 1, 'auditing' => 1,
        '2' => 2, 'rejected' => 2, 'refused' => 2,
        '3' => 3, 'approved' => 3, 'passed' => 3,
        'all' => -1,
    ];

    /**
     * 排序字段 → SQL 列（只在白名单内取值；控制器已严格校验，非法值到不了这里）。
     * p. = eb_store_product，e. = eb_meishida_product_ext（平台列表一律 LEFT JOIN，审核列表 INNER JOIN）。
     */
    public const SORT_COLUMNS = [
        'create_time' => 'p.create_time',
        'price' => 'p.price',
        'min_price' => 'p.min_price',
        'stock' => 'p.stock',
        'sales' => 'p.sales',
        'sort' => 'p.sort',
        'product_id' => 'p.product_id',
        'quality_score' => 'e.quality_score',
        'audit_status' => 'e.audit_status',
        'update_time' => 'e.update_time',
        'submit_time' => 'e.submit_time',
        'name' => 'p.store_name',
        'audit_time' => 'e.audit_time',
    ];

    /** 售价口径 SQL（与 formatRow 展示同源：min_price>0 取 min_price，否则 price） */
    private const SALE_PRICE_SQL = '(CASE WHEN p.min_price > 0 THEN p.min_price ELSE p.price END)';

    /** 商品名称首字母（拼音）排序：先剥掉开头标点/括号（【安井】按「安」排），再转 GBK 排序（GBK 序≈拼音 A→Z） */
    private const NAME_SORT_SQL = "CONVERT(REGEXP_REPLACE(COALESCE(p.store_name, ''), '^[[:punct:][:space:]【】［］〔〕《》〈〉「」『』〖〗（）()“”‘’·]+', '') USING gbk)";

    /**
     * 审核队列行字段（分页查询用；2026-12-21 三态 state 筛选/排序分支必须与主查询取同一组列，
     * 否则 formatRow 会读不到 image/is_price_negotiable 等判定字段）。
     */
    private const AUDIT_ROW_FIELDS = 'p.product_id,p.mer_id,p.store_name,p.bar_code,p.cate_id,p.cate_code,p.unit_name,p.price,p.min_price,p.cost,p.stock,p.status,p.is_show,p.is_price_negotiable,p.create_time,p.image,p.slider_image,p.refusal';

    // ==================================================================
    // 平台端：商品库列表
    // ==================================================================
    public function platformList(array $params): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];

        // ===== v2 筛选项归一/校验（2026-12-20）：不传一律走原分支，传了非法值直接 400 =====
        //   mer_name / min_price / max_price / stock_state / updated_within
        $f = $this->normalizePlatformFilters($params);
        if ($f['error'] !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $f['error']];
        }

        // ===== 2026-12-21 分类筛选归一（多值 + 含子类；非法值 400）=====
        //   cate_id / cate_ids → eb_store_category（平台分类树，p.cate_id）
        //   cate_code / cate_codes → msd_cate_def（采购分类码树，p.cate_code）
        //   with_children 默认 1：传父级自动含全部后代；显式 0 = 精确匹配（兼容老行为）
        $cateFilter = V6CategoryFilter::parseFilter($params);
        if ($cateFilter['error'] !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $cateFilter['error']];
        }

        // 2026-12-20：一律 LEFT JOIN ext。ext.product_id 是主键（1:1，不会放大行数）；
        //   用途：sort=quality_score/audit_status/update_time 与 updated_within 要读 ext 列。
        //   不传新参数时结果集与改造前逐行一致（见 03-验证结果.md 回归对比）。
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);

        // 过滤
        if (!empty($params['keyword'])) {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], (string)$params['keyword']) . '%';
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('p.store_name', $kw)->whereOr('p.bar_code', 'like', $kw);
            });
        }
        if (!empty($params['mer_id'])) {
            $q->where('p.mer_id', (int)$params['mer_id']);
        }
        // 分类（含子类已展开为 IN 集合；一次查树 + 内存展开，见 V6CategoryFilter）
        V6CategoryFilter::applyToQuery($q, $cateFilter);

        // ---- v2：商户名模糊（%kw%）。先查商户表拿 mer_id 集合再 whereIn，避免 JOIN 商户表放大行数 ----
        if ($f['mer_name'] !== '') {
            $merIds = $this->merIdsByName($f['mer_name']);
            $q->whereIn('p.mer_id', $merIds ?: [-1]);
        }
        // ---- v2：售价区间（口径与列表展示完全一致：min_price>0 取 min_price，否则 price）----
        if ($f['min_price'] !== null) {
            $q->whereRaw(self::SALE_PRICE_SQL . ' >= ?', [$f['min_price']]);
        }
        if ($f['max_price'] !== null) {
            $q->whereRaw(self::SALE_PRICE_SQL . ' <= ?', [$f['max_price']]);
        }
        // ---- v2：库存状态（阈值 10 与前端文案一致；stock 为 NULL 时三种状态都不命中）----
        if ($f['stock_state'] === 'out') {
            $q->whereRaw('p.stock <= 0');
        } elseif ($f['stock_state'] === 'low') {
            $q->whereRaw('p.stock > 0 AND p.stock <= ' . self::STOCK_LOW_MAX);
        } elseif ($f['stock_state'] === 'in') {
            $q->whereRaw('p.stock > ' . self::STOCK_LOW_MAX);
        }
        // ---- v2：更新时间窗口（真源 ext.update_time；无 ext 行 = 无更新时间，窗口内筛不到，口径见 caliber）----
        if ($f['updated_within'] !== null) {
            $cut = date('Y-m-d H:i:s', time() - $f['updated_within']['days'] * 86400);
            if ($f['updated_within']['old']) {
                $q->where('e.update_time', '<', $cut);
            } else {
                $q->where('e.update_time', '>=', $cut);
            }
        }
        // ---- 2026-12-22 B1：显式更新时间区间（updated_from / updated_to），同样读 ext.update_time ----
        if ($f['updated_from'] !== null) {
            $q->where('e.update_time', '>=', $f['updated_from']);
        }
        if ($f['updated_to'] !== null) {
            $q->where('e.update_time', '<=', $f['updated_to']);
        }
        // ===== 2026-12-21 页签计数同口径：先把「非页签维度」的筛选条件克隆一份 =====
        //   否则分类/关键词/商户等筛选下去后，页签仍显示全站数 → 又变成「页签 86 / 点进去 5」。
        //   页签维度 = status / audit_status / is_show / on_sale（下面才叠加，不进 clone）。
        $tabBaseQuery = clone $q;

        // ---- 页签口径（审核态统一走 ext.audit_status，与 /product/audit/list、/workbench 同源）
        //   pending   status=0  → e.audit_status=1（待审核，= 审核队列）
        //   rejected  status=-1 → e.audit_status=2（已驳回）
        //   draft     audit_status=0（草稿；后端已支持，前端待接线）
        //   on_sale   on_sale=1 或 status=1 → V6ProductCaliber::onSaleSql()（审核通过+已上架+有库存）
        //   off_shelf status=-2 → audit_status=3 且非在售（status<>1 或 is_show<>1 或 stock<=0）
        //   其余 status 值仍按 p.status 原样过滤（兼容旧调用）
        // 2026-12-21 修复：旧调用只传 status=1&is_show=1（漏 audit_status=3 / stock>0）→ 列表 108 而页签 82；
        //   现在 status=1 直接走统一在售口径，页签与列表同一条件。
        $onSaleParam = (int)($params['on_sale'] ?? 0) === 1;
        $statusRaw = $params['status'] ?? null;
        $statusFilter = ($statusRaw === '' || $statusRaw === null) ? null : (int)$statusRaw;
        if ($onSaleParam) {
            // on_sale=1 为显式在售请求：忽略互相矛盾的 status 维度
            $statusFilter = null;
        }
        $auditStatus = null;
        $auditTab = '';
        if (isset($params['audit_status']) && $params['audit_status'] !== '' && $params['audit_status'] !== null) {
            $auditStatus = (int)$params['audit_status'];
            $auditTab = 'audit_status=' . $auditStatus;
        } elseif ($statusFilter === 0) {
            $auditStatus = 1;
            $auditTab = 'pending';
        } elseif ($statusFilter === -1) {
            $auditStatus = 2;
            $auditTab = 'rejected';
        } elseif ($statusFilter === -2) {
            $auditStatus = 3;
            $auditTab = 'off_shelf';
        }
        $onSaleApplied = false;
        if ($onSaleParam || $statusFilter === 1) {
            V6ProductCaliber::applyOnSale($q);
            $onSaleApplied = true;
        } elseif ($auditStatus !== null) {
            // 2026-12-20：ext 已在方法开头 LEFT JOIN，这里不再重复 join（同一别名二次 join 会 SQL 报错）
            $q->where('e.audit_status', $auditStatus);
        }
        if ($onSaleApplied) {
            // 在售口径已含 status=1 / is_show=1 / audit_status=3 / stock>0，不再叠加（避免自相矛盾得到 0）
        } elseif ($auditTab === 'off_shelf') {
            V6ProductCaliber::applyOffShelf($q);
        } elseif ($statusFilter !== null && $auditTab === '') {
            $q->where('p.status', $statusFilter);
        }
        if (!$onSaleApplied && isset($params['is_show']) && $params['is_show'] !== '' && $params['is_show'] !== null) {
            $q->where('p.is_show', (int)$params['is_show']);
        }

        $total = (clone $q)->count();

        // ===== 2026-12-21 合计行（筛选后全量，不是当前页；老板问的 4 个口径一次全给）=====
        //   SUM(stock) / SUM(售价*stock) / SUM(成本*stock) / SUM(毛利) 全给，前端按需展示；
        //   取不到只降级该项，不 0 兜底。with_sum=0 可显式不返回（省一次聚合）。
        $summary = null;
        if ((int)($params['with_sum'] ?? 1) !== 0) {
            try {
                $summary = V6ProductCaliber::querySummary($q, true);
            } catch (\Throwable $e) {
                $degraded[] = 'product.summary';
            }
        }
        [$sort, $dir] = $params['sort'];
        $sortCol = self::SORT_COLUMNS[$sort] ?? 'p.create_time';
        if (strpos($sortCol, 'e.') === 0) {
            // ext 维度排序：缺 ext 行 / 空值恒排最后（与前端「缺值恒排最后，不拿 0 冒充」口径一致）
            $q->orderRaw('CASE WHEN ' . $sortCol . ' IS NULL THEN 1 ELSE 0 END ASC');
        }
        if ($sort === 'price') {
            // 2026-12-27 售价排序与展示同口径（min_price>0 取 min_price，否则 price）；只按 p.price 排会和列里看到的数对不上
            $q->orderRaw(self::SALE_PRICE_SQL . (strtolower((string)$dir) === 'asc' ? ' ASC' : ' DESC'));
        } elseif ($sort === 'cost') {
            // 2026-12-27 供货价排序（老板追加：金额类列给正倒序）：未录（NULL 或 <=0，页面显示「—」）恒排最后
            $q->orderRaw('CASE WHEN p.cost IS NULL OR p.cost <= 0 THEN 1 ELSE 0 END ASC');
            $q->orderRaw('p.cost ' . (strtolower((string)$dir) === 'asc' ? 'ASC' : 'DESC'));
        } elseif ($sort === 'name') {
            // 2026-12-30：商品名称首字母（拼音 A→Z / Z→A）排序
            $q->orderRaw(self::NAME_SORT_SQL . (strtolower((string)$dir) === 'asc' ? ' ASC' : ' DESC'));
        } else {
            $q->order($sortCol, $dir);
        }
        $rows = $q->field('p.product_id,p.mer_id,p.store_name,p.bar_code,p.cate_id,p.cate_code,p.unit_name,p.price,p.min_price,p.cost,p.stock,p.status,p.is_show,p.is_price_negotiable,p.sales,p.create_time,p.image,p.slider_image,p.spec_type')
            // 稳定次序：排序字段大量并列时，缺省 ORDER 会让同一行在翻页间漂移/重复
            ->order('p.product_id', 'desc')
            ->page($page, $pageSize)
            ->select()->toArray();

        $ids = array_map(static function ($r) {
            return (int)$r['product_id'];
        }, $rows);
        $ext = $this->extMap($ids);
        // 2026-12-30：列表行下发「待审供货价」（卖家已提交、待平台通过的新值；与审核台 cost_impact 同源）
        $pendingCostMap = [];
        try {
            $pendingCostMap = \app\common\services\meishida\ProductMaterialPendingService::pendingCostMap($ids);
        } catch (\Throwable $e) {
            $degraded[] = 'product.pending_cost_list';
        }
        $merNames = $this->merNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['mer_id'];
        }, $rows))));
        $cates = $this->cateNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['cate_id'];
        }, $rows))));

        if (!$ext && $ids) {
            $degraded[] = 'product.quality';
        }

        $list = [];
        foreach ($rows as $r) {
            $item = $this->formatRow($r, $ext[(int)$r['product_id']] ?? null, $merNames, $cates, true, $degraded);
            $list[] = $this->withPendingCost($item, $r, $pendingCostMap[(int)$r['product_id']] ?? null);
        }

        // 页签计数（2026-12-21：与列表**同一批筛选条件**，只去掉页签维度 → 切页签不会出现数字漂移）
        $tabCounts = null;
        try {
            $tabCounts = $this->productTabCounts($tabBaseQuery);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[DW21-TABCOUNT] ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
            $degraded[] = 'product.tab_counts';
        }
        $extra = ['caliber' => $this->caliber()];
        if ($tabCounts !== null) {
            $extra['tab_counts'] = $tabCounts;
        }
        if ($summary !== null) {
            $extra['summary'] = $summary;
        }

        return [
            'data' => V6Support::pageEnvelope($list, (int)$total, $page, $pageSize, $extra),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    /**
     * 商品库 v2 筛选项归一 + 校验（2026-12-20）。
     * 键名与前端 ProductList.vue / src/api/product.ts 完全一致（不是后端自拟）：
     *   mer_name / min_price / max_price / stock_state(in|low|out) / updated_within(d1|d7|d30|old)
     * 不传或空串 → '' 或 null（不筛，与改造前逐字一致）；非法 → error 400（控制器统一转信封）。
     * @return array{mer_name:string,min_price:?float,max_price:?float,stock_state:string,updated_within:?array,error:?array}
     */
    private function normalizePlatformFilters(array $params): array
    {
        // 2026-12-23 B1：商户名筛选契约名 mer_name_like（优先）；老参数 mer_name 未传新名时照旧生效。
        //   长度上限 64（与 ListFilter::TEXT_MAX 同值）：Service 被直接调用时也守住这条边界。
        $merNameLikeRaw = $params['mer_name_like'] ?? null;
        $merNameLike = is_scalar($merNameLikeRaw) ? trim((string)$merNameLikeRaw) : '';
        if ($merNameLike !== '' && mb_strlen($merNameLike, 'UTF-8') > 64) {
            return [
                'mer_name' => '', 'min_price' => null, 'max_price' => null, 'stock_state' => '',
                'updated_within' => null, 'updated_from' => null, 'updated_to' => null,
                'error' => [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'mer_name_like 最长 64 个字符',
                    'data' => ['field' => 'mer_name_like'],
                ],
            ];
        }
        $out = [
            'mer_name' => $merNameLike !== '' ? $merNameLike : trim((string)($params['mer_name'] ?? '')),
            'min_price' => null,
            'max_price' => null,
            'stock_state' => '',
            'updated_within' => null,
            'updated_from' => null,
            'updated_to' => null,
            'error' => null,
        ];

        foreach (['min_price', 'max_price'] as $key) {
            $raw = $params[$key] ?? null;
            if ($raw === null || $raw === '') {
                continue;
            }
            $s = trim((string)$raw);
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $s)) {
                $out['error'] = [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => $key . ' 需为 >=0 的金额（元，最多两位小数）',
                    'data' => ['field' => $key],
                ];
                return $out;
            }
            $out[$key] = round((float)$s, 2);
        }
        if ($out['min_price'] !== null && $out['max_price'] !== null && $out['min_price'] > $out['max_price']) {
            $out['error'] = [
                'http' => 400,
                'code' => 'PARAM_INVALID',
                'message' => 'min_price 不能大于 max_price',
                'data' => ['field' => 'min_price'],
            ];
            return $out;
        }

        $stock = strtolower(trim((string)($params['stock_state'] ?? '')));
        if ($stock !== '') {
            if (!in_array($stock, ['in', 'low', 'out'], true)) {
                $out['error'] = [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'stock_state 仅支持 in（有货 >10）/ low（1–10）/ out（<=0）',
                    'data' => ['field' => 'stock_state', 'accepted' => ['in', 'low', 'out']],
                ];
                return $out;
            }
            $out['stock_state'] = $stock;
        }

        $uw = strtolower(trim((string)($params['updated_within'] ?? '')));
        if ($uw !== '') {
            if ($uw === 'old') {
                $out['updated_within'] = ['days' => 30, 'old' => true];
            } elseif (isset(self::UPDATED_WITHIN_ALIAS[$uw])) {
                $out['updated_within'] = ['days' => (int)self::UPDATED_WITHIN_ALIAS[$uw], 'old' => false];
            } else {
                $out['error'] = [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'updated_within 仅支持 d1 / d7 / d30 / old（也兼容 1d / 7d / 30d）',
                    'data' => ['field' => 'updated_within', 'accepted' => ['d1', 'd7', 'd30', 'old']],
                ];
                return $out;
            }
        }

        // 2026-12-22 B1：更新时间区间 updated_from / updated_to（与 updated_within 并存，区间优先）
        [$uf, $ut, $uerr] = $this->normalizeUpdatedRange($params);
        if ($uerr !== null) {
            $out['error'] = $uerr;
            return $out;
        }
        $out['updated_from'] = $uf;
        $out['updated_to'] = $ut;

        return $out;
    }

    /**
     * 2026-12-22 B1：商品库「更新时间」区间（updated_from / updated_to）。
     * 与 updated_within（d1/d7/d30/old）并存：显式区间优先，两者都传时以区间为准。
     * 值已在控制器用 ListFilter 归一成 Y-m-d H:i:s；这里再走一遍 parseDateParam 兜底（直接调 service 的演练路径）。
     * @return array{0:?string,1:?string,2:?array}
     */
    private function normalizeUpdatedRange(array $params): array
    {
        [$from, $errFrom] = self::parseDateParam($params['updated_from'] ?? '', false);
        if ($errFrom !== null) {
            return [null, null, $errFrom];
        }
        [$to, $errTo] = self::parseDateParam($params['updated_to'] ?? '', true);
        if ($errTo !== null) {
            return [null, null, $errTo];
        }
        if ($from !== null && $to !== null && $from > $to) {
            return [null, null, [
                'http' => 400,
                'code' => 'PARAM_INVALID',
                'message' => 'updated_from 不能晚于 updated_to',
                'data' => ['field' => 'updated_from'],
            ]];
        }
        return [$from, $to, null];
    }

    // ==================================================================
    // 平台端：审核队列（status=0，默认等待时长降序 = create_time 升序）
    // ==================================================================
    public function auditList(array $params): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];

        // 待审队列真源 = eb_meishida_product_ext.audit_status（0/1/2/3）。
        // 2026-12-20：新增「状态维度」status（默认 1=待审核，保持改造前行为）；
        //   3=已通过 / 2=已驳回 / 0=草稿 / all=全部（全部仍有 ext 行，无 ext 的商品不能进审核台，口径见 caliber）。
        $f = $this->normalizeAuditQueueParams($params);
        if ($f['error'] !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $f['error']];
        }
        $q = $this->auditBaseQuery($params, $f, $f['status']);

        // 风险筛选：missing_cert / missing_cost / negotiable / timeout(audit_timeout)
        // 关键修复：条件全部下推 SQL，count() 与 list() 用同一条件，total 不再随 pageSize 变；
        //          不再「先分页再内存过滤」，也不存在 500 行上限。
        $risk = $this->normalizeRisk((string)($params['risk'] ?? ''));
        if ($risk !== '') {
            $applied = $this->applyRiskFilter($q, $risk, $this->riskCutoff());
            if (!$applied) {
                // 未知枚举：fail-open（不过滤）但显式声明，避免静默返回全量
                $degraded[] = 'product.risk.unknown';
            }
        }

        // ===== 2026-12-21 P0-3：三态「可过 / 不可过 / 需确认」参数 =====
        // 口径真源 = V6ProductPrecheckService（与 V6ProductWriteService::decideOne 的通过前置校验同源）。
        //   state=approvable|reject|confirm → 只看某态；sort=state → 可过优先（order=asc 默认）。
        $stateParam = V6ProductPrecheckService::normalizeState($params['state'] ?? null);
        if ($stateParam['error'] !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $stateParam['error']];
        }
        $stateFilter = (string)$stateParam['value'];

        // 排序：submit_time / audit_time / wait_hours 均在白名单；未显式传时按状态推导默认值
        //   （status=3/2 必须 audit_time desc —— 老板口径：已处理件按审核时间倒序，不能按提交时间乱序）
        // 控制器已按白名单校验并带默认值；直接调 service（如演练）时不传 sort 也能落到状态默认值
        // 2026-12-21：新增 state（可过优先）—— state 不是 SQL 列，只能取全量 id 后在内存排。
        $sortPair = $params['sort'] ?? null;
        [$sort, $dir] = is_array($sortPair) && count($sortPair) === 2 ? array_values($sortPair) : ['', ''];
        $sort = is_string($sort) ? $sort : '';
        $dir = is_string($dir) ? $dir : '';
        if ($sort === '' || ($sort !== 'wait_hours' && $sort !== 'state' && !isset(self::SORT_COLUMNS[$sort]))) {
            if (in_array($f['status'], [2, 3], true)) {
                [$sort, $dir] = ['audit_time', 'desc'];
            } elseif ($f['status'] === 0) {
                [$sort, $dir] = ['submit_time', 'desc'];
            } else {
                [$sort, $dir] = ['create_time', 'asc'];
            }
        }
        if ($dir !== 'asc' && $dir !== 'desc') {
            $dir = 'asc';
        }
        $sortByState = ($sort === 'state');

        // 三态结果 map。待审队列（status=1）必须算**当前筛选下全部待审**（顶部 pass_summary 不只看当前页，
        //   与旧版口径一致）；state 筛选 / sort=state 也必须在分页前先算全量，否则筛/排会漏页。
        $passStates = [];
        $passStatesOk = true;
        $scopeIds = null;
        $needFullStates = ($f['status'] === 1) || $stateFilter !== '' || $sortByState;
        if ($needFullStates) {
            $scopeQ = clone $q;
            if ($sortByState) {
                // state 非 SQL 列：SQL 侧只取稳定次序，全量 id 拿到后按三态优先级内存排
                $scopeQ->order('p.create_time', 'asc')->order('p.product_id', 'asc');
            } else {
                $this->applyAuditOrder($scopeQ, $sort, $dir);
            }
            $scopeRows = $scopeQ->field('p.product_id')->select()->toArray();
            $scopeIds = array_values(array_map(static function ($r0) {
                return (int)$r0['product_id'];
            }, $scopeRows));
            $passStates = $this->precheckSafe($scopeIds, [], $degraded);
            // 严格相等：少算一件就不下发 pass_summary（数字宁可缺失，也不许算错）
            $passStatesOk = (count($passStates) === count($scopeIds));
        }

        // 顶部三态计数（仅待审队列有意义：已通过/已驳回全都是「非待审」，计数无业务含义 → null）
        $passSummary = null;
        if ($f['status'] === 1 && $passStatesOk) {
            $passSummary = V6ProductPrecheckService::summarize($passStates);
        }

        if ($stateFilter !== '' || $sortByState) {
            // 分页前先按三态筛/排（内存；scope 已是当前筛选条件下全量）
            $picked = [];
            foreach ((array)$scopeIds as $i => $pid) {
                $st = (string)($passStates[$pid]['approve_state'] ?? '');
                if ($stateFilter !== '' && $st !== $stateFilter) {
                    continue;
                }
                $picked[] = ['pid' => (int)$pid, 'i' => (int)$i, 'p' => V6ProductPrecheckService::statePriority($st)];
            }
            if ($sortByState) {
                // 可过优先：order=asc（缺省）→ 可过 / 需确认 / 不可过；desc 反过来。同档保持原等待次序（稳定）
                usort($picked, static function ($a, $b) use ($dir) {
                    $cmp = $dir === 'desc' ? ($b['p'] <=> $a['p']) : ($a['p'] <=> $b['p']);
                    return $cmp !== 0 ? $cmp : ($a['i'] <=> $b['i']);
                });
            }
            $total = count($picked);
            $pageIds = array_map(static function ($x) {
                return (int)$x['pid'];
            }, array_slice($picked, ($page - 1) * $pageSize, $pageSize));
            if ($pageIds) {
                $rows = Db::name('store_product')->alias('p')
                    ->whereIn('p.product_id', $pageIds)
                    ->field(self::AUDIT_ROW_FIELDS)
                    ->select()->toArray();
                // whereIn 不保证次序：按 pageIds 重排，保证跨页不漂移、与内存排序一致
                $rank = array_flip($pageIds);
                usort($rows, static function ($a, $b) use ($rank) {
                    return ($rank[(int)$a['product_id']] ?? 0) <=> ($rank[(int)$b['product_id']] ?? 0);
                });
            } else {
                $rows = [];
            }
        } else {
            $total = (clone $q)->count();
            $this->applyAuditOrder($q, $sort, $dir);
            $rows = $q->field(self::AUDIT_ROW_FIELDS)
                ->page($page, $pageSize)
                ->select()->toArray();
        }

        $ids = array_map(static function ($r) {
            return (int)$r['product_id'];
        }, $rows);
        $ext = $this->extMap($ids);
        $merNames = $this->merNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['mer_id'];
        }, $rows))));
        $cates = $this->cateNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['cate_id'];
        }, $rows))));

        // 2026-12-21 P0-3：非待审队列（status≠1 且没走 state 筛选/排序分支）此前没算过三态，
        //   这里至少给当前页每行算一次（复用已查出的商品行 + ext 行 → 只多 2 次查询：SKU/档位价）。
        //   待审队列已在上面的全量 scope 里算过，不会重复查库。
        if (!$passStates) {
            $productMap = [];
            foreach ($rows as $r0) {
                $productMap[(int)$r0['product_id']] = $r0;
            }
            $passStates = $this->precheckSafe($ids, ['products' => $productMap, 'ext' => $ext], $degraded);
        }

        $now = time();
        // 2026-12-20：审核队列每行补「本次变更（待审）」摘要（1 次批量查询，不 N+1）。
        // 用途：①列表页「待审变更 N 项」标识 ②运营据此区分「首次上架审核」与「在售资料变更复审」。
        // 主图/图集已在 ProductMaterialPendingService 内部排除（免审即时生效，不再进审核）。
        $pendingMap = [];
        try {
            $pendingMap = \app\common\services\meishida\ProductMaterialPendingService::pendingMapForRows($rows, $ext);
        } catch (\Throwable $e) {
            $degraded[] = 'product.pending_list';
        }
        // 2026-12-30：审核队列行也下发「待审供货价」具体数值（审核员打开队列/抽屉即可看到 旧 → 新）
        $pendingCostMap = [];
        try {
            $pendingCostMap = \app\common\services\meishida\ProductMaterialPendingService::pendingCostMap($ids);
        } catch (\Throwable $e) {
            $degraded[] = 'product.pending_cost_list';
        }
        $list = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $e = $ext[$pid] ?? null;
            $item = $this->formatRow($r, $e, $merNames, $cates, true, $degraded);
            // 时长口径（2026-12-20）：待审 = 已等待（now - create_time，与改造前逐字一致）；
            //   已通过/已驳回 = 审核耗时（audit_time - submit_time，submit 缺失回退 create_time）；
            //   草稿 = null（还没提交，不谈等待）。wait_kind 显式告诉前端该列该写「等待」还是「审核耗时」。
            $createdTs = strtotime((string)$r['create_time']);
            $auditSt = $e !== null ? (int)($e['audit_status'] ?? 0) : 1;
            $waitKind = null;
            $waitSeconds = null;
            if ($auditSt === 1) {
                $waitSeconds = $createdTs ? max(0, $now - $createdTs) : null;
                $waitKind = 'pending_wait';
            } elseif ($auditSt === 2 || $auditSt === 3) {
                $subTs = strtotime((string)self::extTime($e['submit_time'] ?? null));
                if (!$subTs) {
                    $subTs = $createdTs;
                }
                $audTs = strtotime((string)self::extTime($e['audit_time'] ?? null));
                $waitSeconds = ($subTs && $audTs && $audTs >= $subTs) ? ($audTs - $subTs) : null;
                $waitKind = 'audit_duration';
            }
            $item['wait_seconds'] = $waitSeconds;
            $item['wait_hours'] = $waitSeconds === null ? null : round($waitSeconds / 3600, 1);
            $item['wait_text'] = $waitSeconds === null ? null : $this->waitText($waitSeconds);
            $item['wait_kind'] = $waitKind;
            // 超时只对待审有意义（已审结件不再挂「超时」）
            $item['is_timeout'] = ($auditSt === 1 && $waitSeconds !== null) ? ($waitSeconds > 86400) : null;
            $item['risk'] = $this->riskTags($r, $e);
            $item['missing_count'] = count($this->missingFields($e));
            // 2026-12-21 P0-3：每行三态（一眼看出能不能直接通过）+ 阻断清单
            //   approve_state: approvable 可过 / reject 不可过 / confirm 需确认（负毛利）
            //   blocker_text : 「售价≤0、缺成本」这种一行文案；blockers[] 给悬停/展开看详情
            $ck = $passStates[$pid] ?? null;
            if ($ck === null) {
                // 预检缺失（极端：两次查询之间商品被删）→ 安全侧一律「不可过」，绝不给「可过」
                $item['approve_state'] = V6ProductPrecheckService::STATE_REJECT;
                $item['approve_state_text'] = V6ProductPrecheckService::STATE_TEXT[V6ProductPrecheckService::STATE_REJECT];
                $item['blocker_text'] = '状态待刷新';
                $item['blockers'] = [];
            } else {
                $item['approve_state'] = (string)$ck['approve_state'];
                $item['approve_state_text'] = (string)$ck['approve_state_text'];
                $item['blocker_text'] = (string)$ck['blocker_text'];
                $item['blockers'] = (array)$ck['blockers'];
            }
            // 待审变更（在售商品改资料的复审）：has_pending=0 时前端不显示标识
            $pm = $pendingMap[$pid] ?? [
                'has_pending' => 0, 'pending_count' => 0, 'pending_fields' => [], 'pending_time' => '',
                'kept_online' => (int)($r['is_show'] ?? 0) === 1 ? 1 : 0,
            ];
            $item['has_pending'] = (int)$pm['has_pending'];
            $item['pending_count'] = (int)$pm['pending_count'];
            $item['pending_fields'] = $pm['pending_fields'];
            $item['pending_time'] = (string)$pm['pending_time'];
            $item['kept_online'] = (int)$pm['kept_online'];
            $item = $this->withPendingCost($item, $r, $pendingCostMap[$pid] ?? null);
            $list[] = $item;
        }

        // 状态页签计数（待审/已通过/已驳回/草稿/全部）：与列表**同一 where 条件**（只差状态维度），
        //   硬断言 pending+approved+rejected+draft == all（见 03-验证结果.md §3）。
        $tabCounts = null;
        try {
            $tabCounts = $this->auditTabCounts($params, $f);
        } catch (\Throwable $e) {
            $degraded[] = 'product.audit_tab_counts';
        }

        // 风险各 Tab 全量计数（固定按待审队列口径 = 改造前行为；同时吃同一套非状态筛选条件）
        $riskCounts = null;
        try {
            $riskCounts = $this->riskCounts($params, $f);
        } catch (\Throwable $e) {
            $degraded[] = 'product.risk_counts';
        }

        // 兼容旧字段 sort：默认待审「等待时长降序」仍写 wait_desc（改造前就是这个值）
        if ($sort === 'create_time') {
            $sortLabel = $dir === 'asc' ? 'wait_desc' : 'wait_asc';
        } else {
            $sortLabel = $sort . '_' . $dir;
        }
        $extra = [
            'sort' => $sortLabel,
            'status' => $f['status'] === -1 ? 'all' : $f['status'],
            'caliber' => $this->caliber(),
        ];
        if ($tabCounts !== null) {
            $extra['tab_counts'] = $tabCounts;
        }
        if ($riskCounts !== null) {
            $extra['risk_counts'] = $riskCounts;
        }
        // 顶部三态计数（仅待审队列下发；已通过/已驳回全为「非待审」，计数无业务含义 → null 不返回）
        if ($passSummary !== null) {
            $extra['pass_summary'] = $passSummary;
        }

        return [
            'data' => V6Support::pageEnvelope($list, (int)$total, $page, $pageSize, $extra),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    /**
     * 审核台「分类树 + 件数」（2026-12-21 新增）：msd_cate_def 采购分类码树。
     *   scope=pending（默认，待审）/approved/rejected/draft/all/on_sale
     *   件数口径与审核列表**同源**（同一公共 where），父类件数 = 自己 + 全部后代（一条聚合 SQL 后内存汇总）。
     *   注意：分类条件本身不参与树计数（否则树只剩已选分支）；关键词/商户/日期照常参与。
     *   分类树接口不改变审核列表的默认行为（默认仍 status=1 待审）。
     * @param array $params scope / keyword / mer_id / mer_name / date_from / date_to / date_field
     * @return array
     */
    public function auditCategoryTree(array $params): array
    {
        [$scope, $scopeErr] = V6CategoryFilter::normalizeScope($params['scope'] ?? '', 'pending');
        if ($scopeErr !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $scopeErr];
        }
        // 树计数不吃「分类」这个筛选维度本身（否则父类件数会被已选分类截断）
        $treeParams = $params;
        unset($treeParams['cate_id'], $treeParams['cate_ids'], $treeParams['cate_code'], $treeParams['cate_codes'], $treeParams['with_children']);
        // 让日期筛选的「按状态推导字段」与本 scope 对齐：待审/草稿看提交时间，已通过/已驳回看审核时间
        $statusMap = ['pending' => '1', 'draft' => '0', 'approved' => '3', 'rejected' => '2', 'all' => 'all', 'on_sale' => 'all'];
        $treeParams['status'] = $statusMap[$scope] ?? 'all';
        $f = $this->normalizeAuditQueueParams($treeParams);
        if ($f['error'] !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $f['error']];
        }
        $degraded = [];
        try {
            $res = V6CategoryFilter::codeTree([
                'scope' => $scope,
                'with_count' => true,
                'apply' => function ($q) use ($treeParams, $f) {
                    $this->applyAuditCommonFilters($q, $treeParams, $f);
                },
            ]);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[V6-AUDIT-CATE-TREE] ' . get_class($e) . ': ' . $e->getMessage());
            return ['data' => null, 'degraded' => ['product.audit_category_tree']];
        }
        $res['caliber'] = V6ProductCaliber::lines();
        return ['data' => $res, 'degraded' => $degraded];
    }

    // ==================================================================
    // 平台端：审核详情（完整商品详情 + 缺失项清单）
    // ==================================================================
    public function auditDetail(int $productId): array
    {
        $degraded = [];
        $r = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$r) {
            return ['not_found' => true];
        }
        $ext = $this->extMap([$productId])[$productId] ?? null;
        $merNames = $this->merNames([(int)$r['mer_id']]);
        $cates = $this->cateNames([(int)$r['cate_id']]);
        $item = $this->formatRow($r, $ext, $merNames, $cates, true, $degraded);

        // 图集
        $item['images'] = V6Support::images($r['slider_image'] ?? '');
        if (!$item['images'] && !empty($r['image'])) {
            $item['images'] = V6Support::images($r['image']);
        }
        $item['main_image'] = $r['image'] ?? null;

        // 详情图文（extend/video）
        $item['video_link'] = (string)($r['video_link'] ?? '') ?: null;
        $item['store_info'] = (string)($r['store_info'] ?? '') ?: null;

        // SKU 表
        try {
            // 2026-12-23 B1：每个规格自己的售卖单位 / 包装规格（列未就绪时不查，格式层回退商品级）
            $skuUnitColsReady = SkuUnitService::available();
            $skuRows = Db::name('store_product_attr_value')->where('product_id', $productId)
                ->field('value_id,sku,stock,sales,price,cost,ot_price,image,bar_code,unique,weight,volume,min_price'
                    . ($skuUnitColsReady ? ',unit,box_spec' : ''))
                ->order('value_id', 'asc')->select()->toArray();
            $attrs = Db::name('store_product_attr')->where('product_id', $productId)
                ->field('attr_name,attr_values')->select()->toArray();
            $item['sku_list'] = $this->formatSkus(
                $skuRows,
                $degraded,
                (string)($r['unit_name'] ?? ''),
                (string)($ext['box_spec'] ?? '')
            );
            $item['attr_list'] = array_map(static function ($a) {
                return [
                    'name' => (string)$a['attr_name'],
                    'values' => V6Support::toArray($a['attr_values']),
                ];
            }, $attrs);
            if (!$skuRows) {
                $degraded[] = 'product.sku';
            }
        } catch (\Throwable $e) {
            $item['sku_list'] = null;
            $item['attr_list'] = null;
            $degraded[] = 'product.sku';
        }

        // 2026-12-23 取消多档位价：不再读 eb_product_tier_price / eb_meishida_price_tier，
        // 档位数据恒为空数组（历史 1043 行保留归档，不物理删除）
        $item['tier_prices'] = [];
        $item['tier_rules'] = [];

        // 合规字段 + 缺失清单
        $item['compliance'] = $this->compliance($ext);
        $item['missing'] = $this->missingDetails($ext);
        $item['risk'] = $this->riskTags($r, $ext);
        if (!$ext) {
            $degraded[] = 'product.ext';
        }

        // M1 双轨（2026-12-19）：在售商品改资料时，审核台要能「旧值 vs 待审新值」并排看。
        // pending.diff 为逐字段差异（field/label/old/new/old_text/new_text），无待审时为空数组。
        try {
            $pendingSummary = \app\common\services\meishida\ProductMaterialPendingService::summaryForReview($productId);
            $item['pending'] = [
                'has_pending'    => (int)$pendingSummary['has_pending'],
                'pending_count'  => (int)$pendingSummary['pending_count'],
                'pending_fields' => $pendingSummary['pending_fields'],
                'pending_time'   => $pendingSummary['pending_time'],
                'diff'           => \app\common\services\meishida\ProductMaterialPendingService::diffForReview($productId),
                'kept_online'    => (int)($r['is_show'] ?? 0) === 1 ? 1 : 0,
                // 2026-12-20 P0 供货价审核：审核台据此显示「供货价 旧→新 + 会改变分润基数」醒目提示
                'has_cost_pending' => (int)($pendingSummary['has_cost_pending'] ?? 0),
                'cost_impact'      => $pendingSummary['cost_impact'] ?? [],
            ];
        } catch (\Throwable $e) {
            $item['pending'] = [
                'has_pending' => 0, 'pending_count' => 0, 'pending_fields' => [],
                'pending_time' => '', 'diff' => [], 'kept_online' => 0,
                'has_cost_pending' => 0, 'cost_impact' => [],
            ];
            $degraded[] = 'product.pending';
        }

        $item['caliber'] = $this->caliber();
        $item['degraded'] = array_values(array_unique($degraded));
        return ['data' => $item];
    }

    // ==================================================================
    // 商户端：本店商品列表（强制 mer_id；成本/毛利按码裁剪）
    // ==================================================================
    public function merchantList(int $merId, array $params, bool $canViewCost): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];

        // 2026-12-27：无成本查看权限时禁止按供货价 / 商户毛利排序（否则可借排序名次反推成本）
        $sortReq = (string)($params['sort'][0] ?? '');
        if (!$canViewCost && in_array($sortReq, ['cost', 'gross', 'platform_fee', 'line_fee', 'gross_rate'], true)) {
            return ['data' => null, 'degraded' => [], 'error' => [
                'http' => 403,
                'code' => 'PERM_DENIED',
                'message' => '无权限按供货价或商户毛利排序（需要权限码：product.cost.view）',
                'data' => ['missing' => 'product.cost.view'],
            ]];
        }

        // 2026-12-21：统一 LEFT JOIN ext（1:1 不放大行数）。在售口径 / 审核态筛选 / 合计都要读 ext，
        //   过去只在带审核态筛选时 INNER JOIN，导致口径无法统一。
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0)->where('p.mer_id', $merId);
        if (!empty($params['keyword'])) {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], (string)$params['keyword']) . '%';
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('p.store_name', $kw)->whereOr('p.bar_code', 'like', $kw);
            });
        }

        // 分类筛选（2026-12-21 新增：多值 + 含子类，与平台商品库同款实现）
        $cateFilter = V6CategoryFilter::parseFilter($params);
        if ($cateFilter['error'] !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $cateFilter['error']];
        }
        V6CategoryFilter::applyToQuery($q, $cateFilter);

        // 在售口径（2026-12-21 统一）：on_sale=1 或旧调用 status=1 → V6ProductCaliber 同一口径
        $onSale = (int)($params['on_sale'] ?? 0) === 1;
        $statusFilter = (isset($params['status']) && $params['status'] !== '' && $params['status'] !== null)
            ? (int)$params['status'] : null;
        if ($onSale || $statusFilter === 1) {
            V6ProductCaliber::applyOnSale($q);
            $onSale = true;
            $statusFilter = null;
        } elseif ($statusFilter === -2) {
            // 2026-12-27 评审修复：商户「已下架」= 审核通过且非在售（与平台商品库同口径），
            // 不再用 is_show=0 把草稿/待审/驳回混进已下架造成页签重复计数
            V6ProductCaliber::applyOffShelf($q);
            $statusFilter = null;
        }
        if ($statusFilter !== null) {
            $q->where('p.status', $statusFilter);
        }
        if (!$onSale && isset($params['is_show']) && $params['is_show'] !== '' && $params['is_show'] !== null) {
            $q->where('p.is_show', (int)$params['is_show']);
        }
        // 审核态筛选（2026-12-19 修复：此前 m6/product/list 收到 audit_status 却被忽略）
        //   真源 = eb_meishida_product_ext.audit_status；LEFT JOIN 后 NULL 不命中任何审核态 —— 与 /v6/product/list 同口径。
        $auditFilter = self::mapAuditStatus($params['audit_status'] ?? '');
        if ($auditFilter['error'] !== null) {
            return ['data' => null, 'degraded' => [], 'error' => $auditFilter['error']];
        }
        if ($auditFilter['value'] !== null && !$onSale) {
            $q->where('e.audit_status', (int)$auditFilter['value']);
        }
        // 缺成本筛选（运营最常查）
        if (!empty($params['missing_cost'])) {
            $q->where('p.cost', '<=', 0);
        }

        // ===== 2026-12-23 B1：商户商品列表统一筛选（与平台商品库同口径、同 SQL 片段）=====
        //   售卖态多选 status[]：单值 status 仍走上面那段老逻辑（含 on_sale 派生），多选才进这里
        $statusList = array_values(array_unique(array_filter(array_map('intval', (array)($params['status_list'] ?? [])), static function ($v) {
            return $v >= 0;
        })));
        if ($statusList) {
            $q->whereIn('p.status', $statusList);
        }
        //   审核态多选 audit_status[]（真源 ext.audit_status；on_sale 派生口径下不再叠加，避免自相矛盾）
        $auditList = array_values(array_unique(array_filter(array_map('intval', (array)($params['audit_status_list'] ?? [])), static function ($v) {
            return $v >= 0 && $v <= 3;
        })));
        if ($auditList && !$onSale) {
            $q->whereIn('e.audit_status', $auditList);
        }
        //   售价区间：口径与列表展示完全一致（min_price>0 取 min_price，否则 price）
        if (isset($params['price_min']) && $params['price_min'] !== null) {
            $q->whereRaw(self::SALE_PRICE_SQL . ' >= ?', [(float)$params['price_min']]);
        }
        if (isset($params['price_max']) && $params['price_max'] !== null) {
            $q->whereRaw(self::SALE_PRICE_SQL . ' <= ?', [(float)$params['price_max']]);
        }
        //   库存区间（p.stock）
        if (isset($params['stock_min']) && $params['stock_min'] !== null) {
            $q->where('p.stock', '>=', (int)$params['stock_min']);
        }
        if (isset($params['stock_max']) && $params['stock_max'] !== null) {
            $q->where('p.stock', '<=', (int)$params['stock_max']);
        }
        //   更新时间区间（真源 ext.update_time；无 ext 行 = 无更新时间，区间内筛不到）
        if (!empty($params['updated_from'])) {
            $q->where('e.update_time', '>=', (string)$params['updated_from']);
        }
        if (!empty($params['updated_to'])) {
            $q->where('e.update_time', '<=', (string)$params['updated_to']);
        }

        $total = (clone $q)->count();

        // 合计行（2026-12-21）：与平台商品库同一实现；无成本权限时成本/毛利=null（不泄露基数）
        $summary = null;
        if ((int)($params['with_sum'] ?? 1) !== 0) {
            try {
                $summary = V6ProductCaliber::querySummary($q, $canViewCost);
            } catch (\Throwable $e) {
                $degraded[] = 'product.summary';
            }
        }
        [$sort, $dir] = $params['sort'];
        $dirSql = strtolower((string)$dir) === 'asc' ? 'ASC' : 'DESC';
        if ($sort === 'price') {
            // 2026-12-27 售价排序与展示同口径（min_price>0 取 min_price，否则 price）
            $q->orderRaw(self::SALE_PRICE_SQL . ' ' . $dirSql);
        } elseif ($sort === 'cost') {
            // 2026-12-27 供货价排序（老板确认加白）：未填（NULL 或 <=0，页面显示「未填」）恒排最后
            $q->orderRaw('CASE WHEN p.cost IS NULL OR p.cost <= 0 THEN 1 ELSE 0 END ASC');
            $q->orderRaw('p.cost ' . $dirSql);
        } elseif ($sort === 'name') {
            // 2026-12-30：商品名称首字母（拼音 A→Z / Z→A）排序
            $q->orderRaw(self::NAME_SORT_SQL . ' ' . $dirSql);
        } elseif ($sort === 'gross' || $sort === 'platform_fee' || $sort === 'line_fee') {
            // 2026-12-27 商户毛利（预估）/ 平台分润 / 分润对象（中间池）排序（老板确认加白，金额类列全给正倒序）：
            //   三项都是可分配利润（售价 − 供货价）的固定比例（自然单 40% / 50% / 10%，未设置分润对象时平台 90%），
            //   同一商户全体同比例且向下取整单调 → 与按（售价 − 供货价）排序同序；
            //   售价与展示同口径（min_price>0 取 min_price，否则 price）；
            //   缺售价 / 缺供货价 / 售价 < 供货价（基数<0，页面分润列显示「—」）恒排最后
            $q->orderRaw('CASE WHEN p.cost IS NULL OR p.cost <= 0 OR p.price IS NULL OR (' . self::SALE_PRICE_SQL . ') <= 0 OR (' . self::SALE_PRICE_SQL . ' - p.cost) < 0 THEN 1 ELSE 0 END ASC');
            $q->orderRaw('(' . self::SALE_PRICE_SQL . ' - p.cost) ' . $dirSql);
        } elseif ($sort === 'gross_rate') {
            // 2026-12-27 商户毛利率排序（老板追加）：页面口径 = 商户毛利（预估）÷ 售价 = (售价 − 供货价)/售价 × 商户比例
            //   → 与按 (售价 − 供货价)/售价 排序同序；缺售价 / 售价<=0 / 缺供货价 / 售价<供货价（页面显示「—」）恒排最后
            $q->orderRaw('CASE WHEN p.cost IS NULL OR p.cost <= 0 OR p.price IS NULL OR (' . self::SALE_PRICE_SQL . ') <= 0 OR (' . self::SALE_PRICE_SQL . ' - p.cost) < 0 THEN 1 ELSE 0 END ASC');
            $q->orderRaw('((' . self::SALE_PRICE_SQL . ' - p.cost) / NULLIF(' . self::SALE_PRICE_SQL . ', 0)) ' . $dirSql);
        } else {
            $q->order('p.' . $sort, $dir);
        }
        $rows = $q->field('p.product_id,p.mer_id,p.store_name,p.bar_code,p.cate_id,p.cate_code,p.unit_name,p.price,p.min_price,p.cost,p.stock,p.status,p.is_show,p.is_price_negotiable,p.sales,p.create_time,p.image,p.slider_image,p.spec_type')
            // 2026-12-27 评审修复：排序加唯一兜底键 product_id，避免同时间戳商品分页重复/漏件（全选筛选结果少 1 件）
            ->order('p.product_id', 'desc')->page($page, $pageSize)->select()->toArray();

        $ids = array_map(static function ($r) {
            return (int)$r['product_id'];
        }, $rows);
        $ext = $this->extMap($ids);
        // 2026-12-20 G1：列表行下发「待审供货价」（前端 ProductList 的「供货价审核中：¥X → ¥Y」）
        // 口径与审核台 cost_impact 同源；无待审 → pending_cost=null（前端不显示标签，不编造）
        $pendingCostMap = \app\common\services\meishida\ProductMaterialPendingService::pendingCostMap($ids);
        $cates = $this->cateNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['cate_id'];
        }, $rows))));
        if (!$ext && $ids) {
            $degraded[] = 'product.quality';
        }
        if (!$canViewCost) {
            $degraded[] = 'product.cost.hidden';
        }

        $list = [];
        foreach ($rows as $r) {
            $item = $this->formatRow($r, $ext[(int)$r['product_id']] ?? null, [], $cates, $canViewCost, $degraded);
            $pc = $pendingCostMap[(int)$r['product_id']] ?? null;
            if ($pc) {
                $rowCost = round((float)($r['cost'] ?? 0), 2);
                $item['has_cost_pending'] = 1;
                $item['pending_cost'] = [
                    'has_cost_pending' => 1,
                    'cost_pending'     => [
                        'old'         => $rowCost > 0 ? $rowCost : null,
                        'new'         => round((float)$pc['new'], 2),
                        'delta'       => round((float)$pc['new'] - $rowCost, 2),
                        'old_is_null' => $rowCost > 0 ? 0 : 1,
                    ],
                    'pending_time'     => (string)($pc['pending_time'] ?? ''),
                    'sku_diff'         => $pc['sku_diff'] ?? [],
                ];
            } else {
                $item['has_cost_pending'] = 0;
                $item['pending_cost'] = null;
            }
            if (!$canViewCost) {
                $item['cost'] = null;
                $item['gross_profit'] = null;
                $item['gross_profit_rate'] = null;
                $item['cost_state'] = 'hidden';
                // 供货价待审也属于成本信息：无 product.cost.view 时一并裁剪（不泄露基数）
                $item['has_cost_pending'] = 0;
                $item['pending_cost'] = null;
            }
            $list[] = $item;
        }

        $extra = [
            'caliber' => $this->caliber(),
            'cost_visible' => $canViewCost ? 1 : 0,
        ];
        if ($summary !== null) {
            $extra['summary'] = $summary;
        }
        return [
            'data' => V6Support::pageEnvelope($list, (int)$total, $page, $pageSize, $extra),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    // ==================================================================
    // 行格式化
    // ==================================================================
    /**
     * 列表行补「待审供货价」字段（与商户端列表同一结构，前端 PendingCost 直接解析）。
     * 审核期间 cost 仍是旧值（生效值），pending_cost.cost_pending.new 是卖家提交、待平台通过的新值。
     */
    private function withPendingCost(array $item, array $r, ?array $pc): array
    {
        if (!$pc) {
            $item['has_cost_pending'] = 0;
            $item['pending_cost'] = null;
            return $item;
        }
        $rowCost = round((float)($r['cost'] ?? 0), 2);
        $newCost = round((float)($pc['new'] ?? 0), 2);
        $item['has_cost_pending'] = 1;
        $item['pending_cost'] = [
            'has_cost_pending' => 1,
            'cost_pending'     => [
                'old'         => $rowCost > 0 ? $rowCost : null,
                'new'         => $newCost,
                'delta'       => round($newCost - $rowCost, 2),
                'old_is_null' => $rowCost > 0 ? 0 : 1,
            ],
            'pending_time'     => (string)($pc['pending_time'] ?? ''),
            'sku_diff'         => $pc['sku_diff'] ?? [],
        ];
        return $item;
    }

    private function formatRow(array $r, ?array $ext, array $merNames, array $cates, bool $withCost, array &$degraded): array
    {
        $pid = (int)$r['product_id'];
        $priceRaw = ((float)($r['min_price'] ?? 0) > 0) ? (float)$r['min_price'] : (float)($r['price'] ?? 0);
        $costRaw = (float)($r['cost'] ?? 0);
        $costMissing = $costRaw <= 0;

        $salePrice = $priceRaw > 0 ? V6Support::moneyOrNull($priceRaw) : null;
        $cost = ($withCost && !$costMissing) ? V6Support::moneyOrNull($costRaw) : null;
        $gross = null;
        $rate = null;
        if ($withCost && !$costMissing && $priceRaw > 0) {
            $gross = V6Support::moneyOrNull($priceRaw - $costRaw);
            $rate = round(($priceRaw - $costRaw) / $priceRaw * 100, 2);
        }
        if ($withCost && $costMissing) {
            $degraded[] = 'product.cost';
        }

        $quality = null;
        $auditStatus = null;
        $priceRisk = null;
        $submitTime = null;
        $auditTime = null;
        $rejectReason = null;
        $updateTime = null;
        // 2026-12-21：审核人（老板口径「通过了是谁审核的」）。历史 255 件已通过无记录 → null，
        //   前端据此显示「历史数据」；audit_admin_id=0 + 姓名=系统自动 表示免审核自动通过（非人工）。
        $auditAdminId = null;
        $auditAdminName = null;
        if ($ext) {
            $quality = isset($ext['quality_score']) && (int)$ext['quality_score'] > 0 ? (int)$ext['quality_score'] : null;
            $auditStatus = isset($ext['audit_status']) ? (int)$ext['audit_status'] : null;
            $priceRisk = isset($ext['price_risk']) ? (int)$ext['price_risk'] : null;
            $rawAdminId = (int)($ext['audit_admin_id'] ?? 0);
            $auditAdminId = $rawAdminId > 0 ? $rawAdminId : null;
            $rawAdminName = trim((string)($ext['audit_admin_name'] ?? ''));
            $auditAdminName = $rawAdminName !== '' ? $rawAdminName : null;
            // 2026-12-19 补齐商户审核状态页所需三字段（来自 eb_meishida_product_ext）
            $submitTime = self::extTime($ext['submit_time'] ?? null);
            $auditTime = self::extTime($ext['audit_time'] ?? null);
            // 2026-12-20：列表「更新时间」真源（eb_store_product 无 update_time 列）。
            //   ext.update_time 由 MySQL ON UPDATE 维护：商品资料/审核动作写入 ext 时自动刷新。
            //   没有 ext 行 → null（前端显示「—」，不拿 create_time 冒充最后修改时间）。
            $updateTime = self::extTime($ext['update_time'] ?? null);
            $rawReject = trim((string)($ext['reject_reason'] ?? ''));
            // 只在「已驳回」时下发原因：再次提交/通过后不残留历史驳回原因，避免商户误判
            $rejectReason = ($auditStatus === 2 && $rawReject !== '') ? $rawReject : null;
        }

        return [
            'product_id' => $pid,
            'store_name' => (string)$r['store_name'],
            'bar_code' => (string)($r['bar_code'] ?? '') !== '' ? (string)$r['bar_code'] : null,
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => $merNames[(int)$r['mer_id']] ?? null,
            'cate_id' => (int)$r['cate_id'],
            'cate_name' => $cates[(int)$r['cate_id']] ?? null,
            // 2026-12-22：前端「所属分类」两行显示用（大类=pX / 子类=cate_name）
            'cate_main' => $cates['p' . (int)$r['cate_id']] ?? null,
            'cate_sub' => $cates[(int)$r['cate_id']] ?? null,
            // 2026-12-21 只增字段：采购分类码（审核台按 cate_code 筛，商品库列展示/回显同源）
            'cate_code' => (string)($r['cate_code'] ?? '') !== '' ? (string)$r['cate_code'] : null,
            'unit_name' => (string)($r['unit_name'] ?? '') !== '' ? (string)$r['unit_name'] : null,
            'price' => $salePrice,
            'cost' => $cost,
            'cost_state' => $costMissing ? 'missing' : ($withCost ? 'ok' : 'hidden'),
            'gross_profit' => $gross,
            'gross_profit_rate' => $rate,
            'stock' => isset($r['stock']) ? (int)$r['stock'] : null,
            'sales' => isset($r['sales']) ? (int)$r['sales'] : 0,
            'quality_score' => $quality,
            'audit_status' => $auditStatus,
            'audit_status_text' => $auditStatus !== null ? (self::AUDIT_STATUS_TEXT[$auditStatus] ?? null) : null,
            'submit_time' => $submitTime,
            'audit_time' => $auditTime,
            'reject_reason' => $rejectReason,
            // 2026-12-21 只增字段：审核人（null=历史数据无记录）
            'audit_admin_id' => $auditAdminId,
            'audit_admin_name' => $auditAdminName,
            'price_risk' => $priceRisk,
            'risk' => $this->riskTags($r, $ext),
            'status' => (int)$r['status'],
            'status_text' => self::STATUS_TEXT[(int)$r['status']] ?? '未知',
            'is_show' => (int)$r['is_show'],
            'is_show_text' => (int)$r['is_show'] === 1 ? '已上架' : ((int)$r['is_show'] === 2 ? '定时上架' : '未上架'),
            'is_price_negotiable' => (int)($r['is_price_negotiable'] ?? 0) === 1,
            'create_time' => (string)($r['create_time'] ?? ''),
            // 2026-12-20 只增字段：最后更新时间（前端 ProductList「更新时间」列 / updated_within 口径同源）
            'update_time' => $updateTime,
            'image' => (string)($r['image'] ?? '') ?: null,
        ];
    }

    private function formatSkus(array $rows, array &$degraded, string $fbUnit = '', string $fbBoxSpec = ''): array
    {
        if (!$rows) return [];
        $out = [];
        foreach ($rows as $s) {
            $costRaw = (float)($s['cost'] ?? 0);
            if ($costRaw <= 0) {
                $degraded[] = 'product.sku.cost';
            }
            $out[] = [
                'value_id' => (int)$s['value_id'],
                'sku' => (string)$s['sku'],
                'unique' => (string)($s['unique'] ?? ''),
                'stock' => (int)$s['stock'],
                'sales' => (int)$s['sales'],
                'price' => V6Support::moneyOrNull($s['price'] ?? null),
                'cost' => $costRaw > 0 ? V6Support::moneyOrNull($costRaw) : null,
                'ot_price' => V6Support::moneyOrNull($s['ot_price'] ?? null),
                'min_price' => V6Support::moneyOrNull($s['min_price'] ?? null),
                'bar_code' => (string)($s['bar_code'] ?? '') ?: null,
                'image' => (string)($s['image'] ?? '') ?: null,
                'weight' => (float)($s['weight'] ?? 0),
                // 2026-12-23 B1：审核台按「规格自己的单位/包装规格」核对，缺失回退商品级
                'unit' => SkuUnitService::unitOf($s, $fbUnit),
                'box_spec' => SkuUnitService::boxSpecOf($s, $fbBoxSpec),
            ];
        }
        return $out;
    }

    // ==================================================================
    // 审核队列：筛选基座 / 风险条件（SQL 与 riskTags 同源，改一处必须同步另一处）
    // ==================================================================

    /**
     * 审核队列基座（count / list / risk_counts / tab_counts 共用同一套 where，保证数字对得上）。
     *   真源：eb_meishida_product_ext.audit_status（0/1/2/3）；INNER JOIN ext：
     *         没有 ext 行的历史商品进不了审核台（既没审核态也没合规信息，口径见 caliber）。
     *   $status：0/1/2/3 精确；-1 = 全部（不带状态条件）。
     *   新增筛选项（2026-12-20）：mer_name 模糊 / cate_code 含子类 / date_from/date_to。
     */
    private function auditBaseQuery(array $params, array $f, int $status = 1)
    {
        $q = Db::name('store_product')->alias('p')
            ->join('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);
        if (!empty($f['status_list'])) {
            // 2026-12-22 B1：状态多选（status[]=1,3）→ IN；单值走下面的等值分支
            $q->whereIn('e.audit_status', array_map('intval', $f['status_list']));
        } elseif ($status >= 0) {
            $q->where('e.audit_status', $status);
        }
        $this->applyAuditCommonFilters($q, $params, $f);
        // 分类（2026-12-21 多值 + 含子类）：
        //   cate_code/cate_codes → msd_cate_def 采购分类码树（审核台原口径）
        //   cate_id/cate_ids     → eb_store_category 平台分类树（商品库同款，跨页一致）
        if (!empty($f['cate_codes'])) {
            $q->whereIn('p.cate_code', $f['cate_codes']);
        }
        if (!empty($f['cate_ids'])) {
            $q->whereIn('p.cate_id', $f['cate_ids']);
        }
        return $q;
    }

    /**
     * 审核台「非分类、非状态」公共条件（关键词/商户/日期），列表与分类树共用同一份，
     * 保证树上的件数与点进去的列表 total 同源（2026-12-21）。
     * @param mixed $q
     */
    private function applyAuditCommonFilters($q, array $params, array $f): void
    {
        if (!empty($params['keyword'])) {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], (string)$params['keyword']) . '%';
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('p.store_name', $kw)->whereOr('p.bar_code', 'like', $kw);
            });
        }
        if (!empty($params['mer_id'])) {
            $q->where('p.mer_id', (int)$params['mer_id']);
        }
        // 商户名模糊（%kw%）：先拿 mer_id 集合再 whereIn，避免 JOIN 放大行数
        if ($f['mer_name'] !== '') {
            $merIds = $this->merIdsByName($f['mer_name']);
            $q->whereIn('p.mer_id', $merIds ?: [-1]);
        }
        // 日期区间（按 submit_time 或 audit_time；默认按状态推导，见 normalizeAuditQueueParams）
        $this->applyAuditDateFilter($q, $f);
    }

    /** 审核台日期区间下推：submit_time 缺失时回退 p.create_time；audit_time 缺失不命中 */
    private function applyAuditDateFilter($q, array $f): void
    {
        if ($f['date_from'] === null && $f['date_to'] === null) {
            return;
        }
        $field = $f['date_field'];
        if ($field === 'auto') {
            if ($f['status'] === 3 || $f['status'] === 2) {
                $field = 'audit_time';
            } elseif ($f['status'] === 1 || $f['status'] === 0) {
                $field = 'submit_time';
            } else {
                $field = 'coalesce';
            }
        }
        if ($field === 'audit_time') {
            $expr = 'e.audit_time';
        } elseif ($field === 'coalesce') {
            $expr = 'COALESCE(e.audit_time, e.submit_time, p.create_time)';
        } else {
            $expr = 'COALESCE(e.submit_time, p.create_time)';
        }
        if ($f['date_from'] !== null) {
            $q->whereRaw($expr . ' >= ?', [$f['date_from']]);
        }
        if ($f['date_to'] !== null) {
            $q->whereRaw($expr . ' <= ?', [$f['date_to']]);
        }
    }

    /**
     * 审核队列新增筛选项归一 + 状态归一（2026-12-20）。
     * 不传/空串 → 不筛（status 缺省 1=待审，保持改造前行为）；非法 → error 400。
     * @return array{status:int,mer_name:string,cate_codes:array,cate_ids:array,date_from:?string,date_to:?string,date_field:string,error:?array}
     */
    private function normalizeAuditQueueParams(array $params): array
    {
        $out = [
            'status' => 1,
            'status_list' => [],
            'mer_name' => trim((string)($params['mer_name'] ?? '')),
            'cate_codes' => [],
            'cate_ids' => [],
            'date_from' => null,
            'date_to' => null,
            'date_field' => 'auto',
            'error' => null,
        ];

        // ---- status 维度 ----
        $rawStatus = $params['status'] ?? null;
        if ($rawStatus !== null && $rawStatus !== '') {
            $s = strtolower(trim((string)$rawStatus));
            if (!array_key_exists($s, self::AUDIT_QUEUE_STATUS_ALIAS)) {
                $out['error'] = [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'status 仅支持 0/1/2/3 或 all（0=草稿 1=待审 2=已驳回 3=已通过）',
                    'data' => ['field' => 'status', 'accepted' => array_keys(self::AUDIT_QUEUE_STATUS_ALIAS)],
                ];
                return $out;
            }
            $out['status'] = (int)self::AUDIT_QUEUE_STATUS_ALIAS[$s];
        }

        // ---- 2026-12-22 B1：状态多选 status[]=1,3（审核台状态天然多选：0 草稿/1 待审/2 驳回/3 通过）----
        //   多选优先于单值：status 置 -1 表示「不走单值等值过滤」，改由 auditBaseQuery 做 whereIn。
        //   非法项整条 400（不静默丢一项，否则「选了 3 个只筛到 2 个」查不出来）。
        $statusListRaw = $params['status_list'] ?? [];
        if (is_array($statusListRaw) && $statusListRaw) {
            $list = [];
            foreach ($statusListRaw as $one) {
                $s = strtolower(trim((string)$one));
                if (!array_key_exists($s, self::AUDIT_QUEUE_STATUS_ALIAS)) {
                    $out['error'] = [
                        'http' => 400,
                        'code' => 'PARAM_INVALID',
                        'message' => 'status[] 仅支持 0/1/2/3 或 all（0=草稿 1=待审 2=已驳回 3=已通过）',
                        'data' => ['field' => 'status[]', 'accepted' => array_keys(self::AUDIT_QUEUE_STATUS_ALIAS)],
                    ];
                    return $out;
                }
                $list[] = (int)self::AUDIT_QUEUE_STATUS_ALIAS[$s];
            }
            $list = array_values(array_unique($list));
            if (in_array(-1, $list, true)) {
                // all（别名→-1）= 不加状态条件
                $out['status'] = -1;
                $out['status_list'] = [];
            } else {
                $out['status'] = -1;
                $out['status_list'] = $list;
            }
        }

        // ---- 分类（2026-12-21：多值 + 含子类，统一收敛到 V6CategoryFilter）----
        //   cate_code（单值，兼容旧调用）/ cate_codes（多值，逗号分隔）
        //   cate_id（单值）/ cate_ids（多值）—— 审核台也能按平台分类树筛，和商品库口径一致
        $cateFilter = V6CategoryFilter::parseFilter($params);
        if ($cateFilter['error'] !== null) {
            $out['error'] = $cateFilter['error'];
            return $out;
        }
        if (!empty($cateFilter['codes'])) {
            $out['cate_codes'] = !empty($cateFilter['with_children'])
                ? V6CategoryFilter::expandCodes($cateFilter['codes'])
                : array_values(array_unique($cateFilter['codes']));
        }
        if (!empty($cateFilter['ids'])) {
            $out['cate_ids'] = !empty($cateFilter['with_children'])
                ? V6CategoryFilter::expandIds($cateFilter['ids'])
                : array_values(array_unique($cateFilter['ids']));
        }

        // ---- date_field（可选；默认按状态推导）----
        $dateField = strtolower(trim((string)($params['date_field'] ?? '')));
        if ($dateField !== '') {
            $map = ['submit' => 'submit_time', 'submit_time' => 'submit_time',
                'audit' => 'audit_time', 'audit_time' => 'audit_time', 'auto' => 'auto'];
            if (!isset($map[$dateField])) {
                $out['error'] = [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'date_field 仅支持 submit_time / audit_time / auto',
                    'data' => ['field' => 'date_field', 'accepted' => ['submit_time', 'audit_time', 'auto']],
                ];
                return $out;
            }
            $out['date_field'] = $map[$dateField];
        }

        // ---- date_from / date_to（Y-m-d 或 Y-m-d H:i[:s]；date_to 只给日期时取当天 23:59:59）----
        [$from, $errFrom] = self::parseDateParam($params['date_from'] ?? '', false);
        if ($errFrom !== null) {
            $out['error'] = $errFrom;
            return $out;
        }
        [$to, $errTo] = self::parseDateParam($params['date_to'] ?? '', true);
        if ($errTo !== null) {
            $out['error'] = $errTo;
            return $out;
        }
        if ($from !== null && $to !== null && $from > $to) {
            $out['error'] = [
                'http' => 400,
                'code' => 'PARAM_INVALID',
                'message' => 'date_from 不能晚于 date_to',
                'data' => ['field' => 'date_from'],
            ];
            return $out;
        }
        $out['date_from'] = $from;
        $out['date_to'] = $to;
        return $out;
    }

    /** @return array{0:?string,1:?array} [归一后的 datetime 或 null, error 或 null] */
    private static function parseDateParam($raw, bool $isEnd): array
    {
        if ($raw === null || $raw === '') {
            return [null, null];
        }
        $s = trim((string)$raw);
        if ($s === '') {
            return [null, null];
        }
        $dateOnly = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);
        $ok = $dateOnly || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $s);
        if (!$ok) {
            return [null, [
                'http' => 400,
                'code' => 'PARAM_INVALID',
                'message' => ($isEnd ? 'date_to' : 'date_from') . ' 需为 Y-m-d 或 Y-m-d H:i:s',
                'data' => ['field' => $isEnd ? 'date_to' : 'date_from'],
            ]];
        }
        $s = str_replace('T', ' ', $s);
        $ts = strtotime($s);
        if ($ts === false) {
            return [null, [
                'http' => 400,
                'code' => 'PARAM_INVALID',
                'message' => ($isEnd ? 'date_to' : 'date_from') . ' 不是合法日期',
                'data' => ['field' => $isEnd ? 'date_to' : 'date_from'],
            ]];
        }
        if ($dateOnly) {
            return [$isEnd ? date('Y-m-d', $ts) . ' 23:59:59' : date('Y-m-d', $ts) . ' 00:00:00', null];
        }
        return [date('Y-m-d H:i:s', $ts), null];
    }

    /**
     * 分类码展开成「自身 + 所有子孙」（msd_cate_def.parent_code 树，65 行；分类码表是独立前缀表）。
     * 2026-12-21 起实现收敛到 V6CategoryFilter::expandCodes（含单请求缓存，支持多值），本方法仅保留兼容入口。
     */
    private function cateCodesWithChildren(string $code): array
    {
        try {
            return V6CategoryFilter::expandCodes([(string)$code]);
        } catch (\Throwable $e) {
            return [(string)$code];
        }
    }

    /** 商户名模糊 → mer_id 集合（商户表 23 行；仅按名称匹配，不看 is_del，避免删店后商品筛不到） */
    private function merIdsByName(string $name): array
    {
        $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $name) . '%';
        try {
            $ids = Db::name('merchant')->whereLike('mer_name', $kw)->column('mer_id');
        } catch (\Throwable $e) {
            return [];
        }
        return array_values(array_filter(array_map('intval', $ids)));
    }

    /**
     * 审核台状态页签计数：与列表同一 where（只去掉状态维度），一次聚合查询。
     * 硬断言：pending + approved + rejected + draft == all（4 个 audit_status 值互斥且穷尽 0–3）。
     *
     * 2026-12-23 B2：状态维度有两个入参（status 单值 / status_list 多选），两个都必须去掉，
     *   否则 status 走多选写法时 tab_counts 会被收窄成「当前状态」，页签数字全塌。
     */
    private function auditTabCounts(array $params, array $f): array
    {
        $fNoStatus = $f;
        $fNoStatus['status_list'] = [];
        $q = $this->auditBaseQuery($params, $fNoStatus, -1);
        $row = $q->field("COUNT(*) AS all_c,
            SUM(CASE WHEN e.audit_status = 1 THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN e.audit_status = 3 THEN 1 ELSE 0 END) AS approved,
            SUM(CASE WHEN e.audit_status = 2 THEN 1 ELSE 0 END) AS rejected,
            SUM(CASE WHEN e.audit_status = 0 THEN 1 ELSE 0 END) AS draft")->find();
        if (!is_array($row)) {
            throw new \RuntimeException('audit tab_counts query failed');
        }
        $out = [
            'all' => (int)($row['all_c'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'approved' => (int)($row['approved'] ?? 0),
            'rejected' => (int)($row['rejected'] ?? 0),
            'draft' => (int)($row['draft'] ?? 0),
        ];
        $out['sum_check'] = $out['pending'] + $out['approved'] + $out['rejected'] + $out['draft'];
        return $out;
    }

    /** 风险枚举归一（timeout 是前端叫法，规范名 audit_timeout） */
    private function normalizeRisk(string $risk): string
    {
        $risk = strtolower(trim($risk));
        if ($risk === '') {
            return '';
        }
        $alias = [
            'timeout' => 'audit_timeout',
            'cert' => 'missing_cert',
            'cost' => 'missing_cost',
        ];
        return $alias[$risk] ?? $risk;
    }

    /** 超时阈值（字面值口径，与 riskTags/等待时长同源；禁止用 NOW()/UNIX_TIMESTAMP） */
    private function riskCutoff(): string
    {
        return date('Y-m-d H:i:s', time() - 86400);
    }

    /**
     * 把单个风险条件下推到 SQL。返回 false = 不认识的风险码（调用方 fail-open + degraded）。
     * 条件必须与 riskTags() 一一对应：
     *   missing_cert          ⇔ missingFields($ext) 非空（必填 2 项任一为空/全空白；选填不计）
     *   missing_cost          ⇔ (float)p.cost <= 0
     *   negotiable            ⇔ (int)p.is_price_negotiable === 1
     *   audit_timeout/timeout ⇔ 待审（基座已限定 audit_status=1）且 create_time 早于 24 小时
     *   quality_unrated       ⇔ quality_score = 0
     *   quality_low           ⇔ 0 < quality_score < 60
     *   price_not_set         ⇔ price_risk = 1
     *   price_below_line      ⇔ price_risk = 2
     */
    private function applyRiskFilter($q, string $risk, string $cutoff): bool
    {
        switch ($risk) {
            case 'missing_cert':
                $parts = [];
                foreach (self::COMPLIANCE_FIELDS as $field => $meta) {
                    // 只认必填 2 项：选填项（含包装图）缺失不进「缺合规必填/缺资质」统计（2026-12-23 老板最终口径）
                    if (empty($meta['required'])) {
                        continue;
                    }
                    // 字段名来自类内常量，仍做白名单自证，绝不拼外部输入
                    if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $field)) {
                        continue;
                    }
                    $parts[] = "e.`{$field}` IS NULL OR TRIM(e.`{$field}`) = ''";
                }
                if (!$parts) {
                    return false;
                }
                $q->whereRaw('(' . implode(' OR ', $parts) . ')');
                return true;

            case 'missing_cost':
                // PHP 口径：(float)$cost <= 0（列为 NULL 时也按 0 视为未录）
                $q->whereRaw('(p.cost IS NULL OR p.cost <= 0)');
                return true;

            case 'negotiable':
                $q->where('p.is_price_negotiable', 1);
                return true;

            case 'audit_timeout':
                // 基座已限定 e.audit_status=1，故等价于「待审且等待 > 24h」
                $q->whereRaw('p.create_time < ?', [$cutoff]);
                return true;

            case 'quality_unrated':
                $q->where('e.quality_score', 0);
                return true;

            case 'quality_low':
                $q->where('e.quality_score', '>', 0)->where('e.quality_score', '<', 60);
                return true;

            case 'price_not_set':
                $q->where('e.price_risk', 1);
                return true;

            case 'price_below_line':
                $q->where('e.price_risk', 2);
                return true;
        }
        return false;
    }

    /**
     * 审核队列各风险 Tab 的全量计数（供前端 Tab 直接使用）。
     * 口径固定 = 待审队列（改造前行为）：status=1 + 同一套非状态筛选条件。
     */
    private function riskCounts(array $params, array $f): array
    {
        // 2026-12-23 B2：口径固定 = 待审队列，状态维度一律由这里的 $status=1 决定；
        //   status_list（多选写法）必须清掉，否则会把风险 Tab 的计数算成多选状态的件数。
        $f['status_list'] = [];
        $cutoff = $this->riskCutoff();
        $tags = [
            'missing_cert',
            'missing_cost',
            'negotiable',
            'audit_timeout',
            'quality_unrated',
            'quality_low',
            'price_not_set',
            'price_below_line',
        ];
        $out = [];
        foreach ($tags as $tag) {
            $q = $this->auditBaseQuery($params, $f, 1);
            $this->applyRiskFilter($q, $tag, $cutoff);
            $out[$tag] = (int)$q->count();
        }
        $out['timeout'] = $out['audit_timeout']; // 兼容前端别名
        $base = $this->auditBaseQuery($params, $f, 1);
        $out['all'] = (int)$base->count();
        return $out;
    }

    /**
     * 商品库页签计数：唯一真源 ext.audit_status（与审核队列同源）。
     * 口径（2026-12-21：跟随当前筛选，只去掉页签维度）：
     *   all       = 当前筛选下未删除商品总数
     *   draft     = audit_status=0（草稿）
     *   pending   = audit_status=1（待审核）← 必须等于 /product/audit/list 的 total
     *   rejected  = audit_status=2（已驳回）
     *   on_sale   = V6ProductCaliber 在售（审核通过+已上架+有库存）
     *   off_shelf = audit_status=3 且非在售（status<>1 或 is_show<>1 或 stock<=0）
     *   approved  = audit_status=3（审核通过，与卖不卖无关；= on_sale + off_shelf）
     *   no_ext    = 没有 ext 行的商品（口径缺口，单列，不混入任何页签）
     *   deleted   = 全站回收站数（回收站是独立列表，不受当前筛选影响，单独口径）
     * 校验：draft+pending+rejected+on_sale+off_shelf+no_ext = all；approved = on_sale + off_shelf
     *
     * @param mixed|null $base 已带「当前非页签筛选」的查询构造器（platformList 传入）；
     *                          null = 全站口径（审计/演练/旧调用）
     */
    private function productTabCounts($base = null): array
    {
        // 2026-12-21 修平台商品列表 10 个页签计数（DW21-D1/D2 后端部分）
        //   deleted  = 回收站（is_del=1）
        //   sold_out = 缺货：库存 0 但仍在展示
        //   sold_off = 已售罄：库存 0 且已下架
        //
        // 为什么用 Db::query 而不是查询构造器：
        //   实测 think-orm 的 find() 在“无 where 条件的聚合查询”上返回 null
        //   （Db::name(...)->field('COUNT(*) AS c')->find() === null，即使有数据），
        //   而 Db::query 原始 SQL 返回正常。本方法必须算全量（不能加 where 只算未删），
        //   所以固定走 Db::query；SQL 无外部输入拼接，无注入风险。
        //
        // 2026-12-21 口径统一：页签表达式**不再在本类手写**，一律取 V6ProductCaliber::tabSumExprs()。
        //   与列表筛选（applyOnSale / applyOffShelf）、分类树计数（aggFields）、合计（summarySelect）
        //   同一份定义 → 页签「在售 N」与点进去的 total 必然相等。
        $sumExprs = V6ProductCaliber::tabSumExprs('p', 'e');
        $sumSelect = [];
        foreach ($sumExprs as $sumKey => $sumExpr) {
            $sumSelect[] = $sumExpr . ' AS ' . $sumKey;
        }
        if ($base !== null) {
            // 跟随筛选：克隆调用方的查询（已含 p + LEFT JOIN e + 全部非页签 where），只做一次聚合
            $rows = (clone $base)->field(implode(',', $sumSelect))->select()->toArray();
        } else {
            $sql = 'SELECT ' . implode(",\n                ", $sumSelect) . '
                FROM ' . Db::name('store_product')->getTable() . ' p
                LEFT JOIN ' . Db::name('meishida_product_ext')->getTable() . ' e ON e.product_id = p.product_id';
            $rows = Db::query($sql);
        }
        $row = (is_array($rows) && isset($rows[0])) ? $rows[0] : null;
        if (!is_array($row)) {
            throw new \RuntimeException('tab_counts query failed');
        }
        $out = [
            'all' => (int)($row['all_c'] ?? 0),
            'draft' => (int)($row['draft'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'rejected' => (int)($row['rejected'] ?? 0),
            'approved' => (int)($row['approved'] ?? 0),
            'on_sale' => (int)($row['on_sale'] ?? 0),
            'off_shelf' => (int)($row['off_shelf'] ?? 0),
            'no_ext' => (int)($row['no_ext'] ?? 0),
            // 回收站独立列表：全站口径（不受当前筛选影响）
            'deleted' => null,
            'sold_out' => (int)($row['sold_out'] ?? 0),
            'sold_off' => (int)($row['sold_off'] ?? 0),
        ];
        try {
            $out['deleted'] = (int)Db::name('store_product')->where('is_del', 1)->count();
        } catch (\Throwable $e) {
            $out['deleted'] = null; // 取不到就 null（不拿 0 冒充）
        }
        return $out;
    }

    // ==================================================================
    // 风险 / 合规 / 缺失
    // ==================================================================
    private function riskTags(array $r, ?array $ext): array
    {
        $tags = [];
        if ((float)($r['cost'] ?? 0) <= 0) $tags[] = 'missing_cost';
        if ((int)($r['is_price_negotiable'] ?? 0) === 1) $tags[] = 'negotiable';
        $missing = $this->missingFields($ext);
        if ($missing) $tags[] = 'missing_cert';
        if ($ext) {
            $q = (int)($ext['quality_score'] ?? 0);
            if ($q === 0) $tags[] = 'quality_unrated';
            elseif ($q < 60) $tags[] = 'quality_low';
            if ((int)($ext['price_risk'] ?? 0) === 1) $tags[] = 'price_not_set';
            if ((int)($ext['price_risk'] ?? 0) === 2) $tags[] = 'price_below_line';
        }
        $createdTs = strtotime((string)($r['create_time'] ?? ''));
        // 超时 = 待审核（ext.audit_status=1；无 ext 时回退旧口径 p.status=0）且等待 > 24h。
        // 修正前只认 p.status=0（那是商品上架状态），真实超时件永不命中（与 P1-1 同源）。
        $isPending = $ext
            ? ((int)($ext['audit_status'] ?? 0) === 1)
            : ((int)($r['status'] ?? 1) === 0);
        if ($isPending && $createdTs && (time() - $createdTs) > 86400) {
            $tags[] = 'audit_timeout';
        }
        return array_values(array_unique($tags));
    }

    /** 合规字段取值（含同义兜底；缺失返回 null） */
    private function complianceValue(?array $ext, string $field, array $meta)
    {
        $keys = [$field];
        if (!empty($meta['fallback'])) {
            $keys[] = (string)$meta['fallback'];
        }
        foreach ($keys as $k) {
            $v = $ext[$k] ?? null;
            $v = is_string($v) ? trim($v) : $v;
            if (!($v === '' || $v === null)) {
                return $v;
            }
        }
        return null;
    }

    /** 合规字段取值表（缺失返回 null；required=true 即提交必填 2 项，其余为选填） */
    private function compliance(?array $ext): array
    {
        $out = [];
        foreach (self::COMPLIANCE_FIELDS as $field => $meta) {
            // 同义字段只出一行（standard_no 合到 exec_standard），避免商户在两个近似字段间猜
            if (!empty($meta['merged_into'])) {
                continue;
            }
            $v = $this->complianceValue($ext, $field, $meta);
            $out[$field] = [
                'label' => $meta['label'],
                'value' => $v,
                'filled' => $v !== null,
                'required' => !empty($meta['required']),
                'hint' => (string)($meta['hint'] ?? ''),
            ];
        }
        // 辅助项（全部选填）
        foreach (['origin' => '产地', 'net_content' => '净含量', 'box_spec' => '箱规', 'glaze_rate' => '包冰率', 'is_import' => '是否进口'] as $f => $label) {
            $v = $ext[$f] ?? null;
            $out[$f] = ['label' => $label, 'value' => ($v === '' || $v === null) ? null : $v,
                'filled' => !($v === '' || $v === null), 'required' => false, 'hint' => ''];
        }
        return $out;
    }

    /** 缺项 key 列表（只算必填 2 项；选填缺失不算缺项） */
    private function missingFields(?array $ext): array
    {
        $missing = [];
        foreach (self::COMPLIANCE_FIELDS as $field => $meta) {
            if (empty($meta['required'])) {
                continue;
            }
            if ($this->complianceValue($ext, $field, $meta) === null) {
                $missing[] = $field;
            }
        }
        return $missing;
    }

    /** 缺失项清单：每项含「缺什么 → 补什么 → 影响」（只列必填 2 项） */
    private function missingDetails(?array $ext): array
    {
        $out = [];
        foreach ($this->missingFields($ext) as $field) {
            $meta = self::COMPLIANCE_FIELDS[$field];
            $out[] = [
                'field' => $field,
                'label' => $meta['label'],
                'required' => true,
                'missing' => $meta['missing'],
                'fix' => $meta['fix'],
                'impact' => $meta['impact'],
            ];
        }
        if ((float)($ext['_cost'] ?? 0) <= 0) {
            // 成本不在 ext 里，由调用方补充（保持纯函数）
        }
        return $out;
    }

    // ==================================================================
    // 审核队列排序下推 / 三态预检（2026-12-21 P0-3）
    // ==================================================================

    /**
     * 审核队列排序下推 SQL（原先内联在 auditList 里，抽出来供「全量 scope 取 id」与「分页取行」共用，
     *  保证两处次序逐字一致，分页不漂移）。
     *   · wait_hours：表达式排序（见下方绑定注意事项）
     *   · state：非 SQL 列，SQL 侧只给稳定次序，真正排序在内存（可过优先）
     *   · 其它：白名单列 + product_id 稳定次序
     */
    private function applyAuditOrder($q, string $sort, string $dir): void
    {
        if ($sort === 'wait_hours') {
            // 等待/审核耗时排序（表达式算，见 caliber）：
            //   待审 = 已等待（now - create_time）；已通过/已驳回 = 审核耗时（audit_time - submit_time，submit 缺失回退 create_time）
            // 注意：think-orm 的 orderRaw 每条 Raw 的绑定都从位置 1 重新编号，
            //   所以「IS NULL 前置 + 值排序」必须写在**同一条** orderRaw 里（两条会互相覆盖绑定 → HY093）。
            $nowStr = date('Y-m-d H:i:s');
            $waitExpr = 'CASE WHEN e.audit_status = 1 THEN TIMESTAMPDIFF(SECOND, p.create_time, ?)'
                . ' WHEN e.audit_status IN (2,3) THEN TIMESTAMPDIFF(SECOND, COALESCE(e.submit_time, p.create_time), COALESCE(e.audit_time, p.create_time)) END';
            $q->orderRaw('(' . $waitExpr . ') IS NULL ASC, (' . $waitExpr . ') ' . $dir, [$nowStr, $nowStr])
                ->order('p.product_id', 'asc');
            return;
        }
        if ($sort === 'state') {
            $q->order('p.create_time', 'asc')->order('p.product_id', 'asc');
            return;
        }
        $sortCol = self::SORT_COLUMNS[$sort] ?? 'p.create_time';
        if (strpos($sortCol, 'e.') === 0) {
            // ext 维度排序：空值恒排最后（不再出现「未审核/无时间」的件霸占第一页）
            $q->orderRaw('CASE WHEN ' . $sortCol . ' IS NULL THEN 1 ELSE 0 END ASC');
        }
        $q->order($sortCol, $dir)
            // 稳定次序：待审商品 submit/create_time 常大量并列，缺省 ORDER 会让行跨页漂移/重复
            ->order('p.product_id', 'asc');
    }

    /**
     * 三态批量预检（只读）。预检异常**不阻断列表**：降级为空 map + degraded[]，
     *   行上按「不可过」兜底（安全侧：宁可说不能过，也不误标可过）。
     * @param array $pre ['products'=>[pid=>行], 'ext'=>[pid=>行]] 已预取的数据（省查询）
     */
    private function precheckSafe(array $ids, array $pre, array &$degraded): array
    {
        if (!$ids) {
            return [];
        }
        try {
            return V6ProductPrecheckService::batch($ids, $pre);
        } catch (\Throwable $e) {
            $degraded[] = 'product.precheck';
            return [];
        }
    }

    // ==================================================================
    // 关联查询（批量，避免 N+1）
    // ==================================================================
    private function extMap(array $ids): array
    {
        if (!$ids) return [];
        try {
            $rows = Db::name('meishida_product_ext')->whereIn('product_id', $ids)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['product_id']] = $r;
        }
        return $map;
    }

    private function merNames(array $merIds): array
    {
        $merIds = array_values(array_filter(array_unique(array_map('intval', $merIds))));
        if (!$merIds) return [];
        try {
            $rows = Db::name('merchant')->whereIn('mer_id', $merIds)->field('mer_id,mer_name')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['mer_id']] = (string)$r['mer_name'];
        }
        return $map;
    }

    private function cateNames(array $cateIds): array
    {
        $cateIds = array_values(array_filter(array_unique(array_map('intval', $cateIds))));
        if (!$cateIds) return [];
        try {
            $rows = Db::name('store_category')->whereIn('store_category_id', $cateIds)->field('store_category_id,cate_name,pid')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        $pids = [];
        foreach ($rows as $r) {
            $map[(int)$r['store_category_id']] = ['name' => (string)$r['cate_name'], 'pid' => (int)($r['pid'] ?? 0)];
            if ((int)($r['pid'] ?? 0) > 0) $pids[] = (int)$r['pid'];
        }
        // 2026-12-22 补父类名（前端「所属分类」要两行：大类 + 子类）
        $parentNames = [];
        if ($pids) {
            try {
                $prows = Db::name('store_category')->whereIn('store_category_id', array_values(array_unique($pids)))->field('store_category_id,cate_name')->select()->toArray();
                foreach ($prows as $pr) $parentNames[(int)$pr['store_category_id']] = (string)$pr['cate_name'];
            } catch (\Throwable $e) {}
        }
        $out = [];
        foreach ($map as $id => $info) {
            $out[$id] = $info['name'];
            $out['p' . $id] = $parentNames[$info['pid']] ?? '';
        }
        return $out;
    }

    private function waitText(int $seconds): string
    {
        if ($seconds < 3600) return max(1, (int)floor($seconds / 60)) . ' 分钟';
        if ($seconds < 86400) return round($seconds / 3600, 1) . ' 小时';
        return round($seconds / 86400, 1) . ' 天';
    }

    /**
     * audit_status 入参归一（数字 + 页签名都认；空=不筛选）
     * @return array{value:?int,error:?array}
     */
    public static function mapAuditStatus($raw): array
    {
        if ($raw === null) {
            return ['value' => null, 'error' => null];
        }
        $s = strtolower(trim((string)$raw));
        if ($s === '') {
            return ['value' => null, 'error' => null];
        }
        if (array_key_exists($s, self::AUDIT_STATUS_ALIAS)) {
            return ['value' => (int)self::AUDIT_STATUS_ALIAS[$s], 'error' => null];
        }
        return ['value' => null, 'error' => [
            'http' => 400,
            'code' => 'PARAM_INVALID',
            'message' => 'audit_status 仅支持 0/1/2/3（或 draft/pending/rejected/passed）',
            'data' => ['field' => 'audit_status', 'accepted' => array_values(array_unique(array_keys(self::AUDIT_STATUS_ALIAS)))],
        ]];
    }

    /**
     * 严格排序解析（2026-12-20）：控制器与演练脚本共用；纯函数，无 IO。
     *   · sort 显式传了但不在白名单 → 400 PARAM_INVALID（改造前是静默回落默认值）；
     *   · order 显式传了但不是 asc/desc → 400；
     *   · 不传 / 空串 → 用默认值（保持旧调用行为不变）。
     * @return array{field:string,dir:string,error:?array}
     */
    public static function resolveSort($rawSort, $rawOrder, array $whitelist, string $defaultField, string $defaultDir): array
    {
        $field = is_string($rawSort) ? trim($rawSort) : '';
        if ($field !== '' && !in_array($field, $whitelist, true)) {
            return [
                'field' => $defaultField,
                'dir' => $defaultDir,
                'error' => [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'sort 仅支持：' . implode(' / ', $whitelist),
                    'data' => ['field' => 'sort', 'accepted' => $whitelist],
                ],
            ];
        }
        $order = is_string($rawOrder) ? strtolower(trim($rawOrder)) : '';
        if ($order !== '' && $order !== 'asc' && $order !== 'desc') {
            return [
                'field' => $defaultField,
                'dir' => $defaultDir,
                'error' => [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'order 仅支持 asc / desc',
                    'data' => ['field' => 'order', 'accepted' => ['asc', 'desc']],
                ],
            ];
        }
        return [
            'field' => ($field !== '') ? $field : $defaultField,
            'dir' => ($order !== '') ? $order : $defaultDir,
            'error' => null,
        ];
    }

    /** ext 表 datetime 字段归一：空/零值 → null；其它按 Y-m-d H:i:s 原样 */
    private static function extTime($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = trim((string)$v);
        if ($s === '' || strpos($s, '0000-00-00') === 0) {
            return null;
        }
        $ts = strtotime($s);
        return $ts === false || $ts <= 0 ? null : date('Y-m-d H:i:s', $ts);
    }

    private function caliber(): array
    {
        $out = [
            'price' => '售价取 min_price（>0 时）否则 price；成本取 eb_store_product.cost',
            'gross_profit' => '毛利额 = 售价 - 成本；毛利率 = 毛利额/售价；成本<=0 视为未录 → null + degraded',
            'quality' => 'eb_meishida_product_ext.quality_score（0=未评分 → null）',
            'audit_status' => '审核态唯一真源 eb_meishida_product_ext.audit_status（0=草稿 / 1=待审核 / 2=已驳回 / 3=已通过）',
            'audit_fields' => 'submit_time/audit_time 来自 eb_meishida_product_ext（datetime，Asia/Shanghai 字面值，空为 null）；reject_reason 仅在 audit_status=2（已驳回）时下发，避免历史原因残留',
            'audit_filter' => 'audit_status 参数已下推 SQL（INNER JOIN ext）：0/1/2/3 或 draft/pending/rejected/passed；无 ext 行的商品不参与任何审核态筛选',
            'audit_queue' => 'eb_store_product.is_del=0 AND eb_meishida_product_ext.audit_status=1；默认等待时长降序（create_time 升序，product_id 次序稳定）',
            'audit_risk' => 'risk 条件已下推 SQL（missing_cert/missing_cost/negotiable/audit_timeout + quality/price 4 类），count 与 list 同一条件，total 不随 pageSize 变',
            'audit_timeout' => '超时 = 待审核且 create_time 早于当前时间 24 小时（字面值口径，不用 NOW()）',
            'product_tabs' => '商品库页签与列表筛选同源（同一方法生成，2026-12-21）：draft=0 / pending=1 / rejected=2 / approved=3 / on_sale=在售口径(审核通过+已上架+有库存) / off_shelf=已通过非在售(含缺货下架) / no_ext=无审核记录 / deleted / sold_out / sold_off',
            'tab_counts' => 'tab_counts 跟随当前筛选（只去掉页签维度 status/audit_status/is_show/on_sale）：分类/关键词/商户/价格/库存/更新时间筛选后，每个页签数字 = 点该页签进去的 total；deleted 为全站回收站数（独立列表，不受筛选影响）',
            'product_filters' => '商品库筛选项（2026-12-20）：mer_name 为商户名模糊（先查 eb_merchant 拿 mer_id 集合再 whereIn）；min_price/max_price 按「售价」= min_price>0?min_price:price（与列表展示同口径）；stock_state：out=stock<=0 / low=1–10 / in=>10（stock 为 NULL 三种都不命中）；updated_within：d1/d7/d30/old，真源 eb_meishida_product_ext.update_time（无 ext 行不命中）',
            'product_sort' => '商品库排序白名单：create_time/price/min_price/stock/sales/sort/product_id + quality_score/audit_status/update_time（ext 维度，缺值恒排最后）；商户端（m6）另有 cost/gross/platform_fee/line_fee/gross_rate（供货价/商户毛利预估/平台分润/分润对象/商户毛利率，缺值恒排最后，需 product.cost.view）；平台端另有 cost（供货价，缺值恒排最后）；非法 sort/order 一律 400 PARAM_INVALID',
            'update_time' => '列表「最后更新时间」真源 = eb_meishida_product_ext.update_time（MySQL ON UPDATE 维护；eb_store_product 无该列）；无 ext 行 → null（显示「—」，不拿 create_time 冒充）',
            'compliance' => '合规字段来自 eb_meishida_product_ext；每行带 required（true=必填 2 项：保质期/储存温度，false=选填含包装图），missing[]/missing_count 只算 required=true 的项',
            'audit_status_dim' => '审核队列状态维度（2026-12-20）：status=1 待审（默认，保持改造前行为）/3 已通过/2 已驳回/0 草稿/all 全部；非法值 400；INNER JOIN ext：无 ext 行的商品进不了审核台',
            'audit_filters' => '审核队列筛选项：mer_id 精确 / mer_name 模糊 / cate_code+cate_codes（msd_cate_def 按 parent_code 展开含子类，多值逗号分隔）/ cate_id+cate_ids（eb_store_category 平台分类树，含子类）/ keyword（商品名+编码）/ date_from+date_to（默认按状态推导：待审与草稿用 submit_time，缺失回退 create_time；已通过/已驳回用 audit_time；all 用 COALESCE(audit_time, submit_time, create_time)；可用 date_field 显式指定）',
            'audit_sort' => '审核队列排序：submit_time/audit_time/wait_hours + 兼容旧 create_time；status=3/2 未显式传 sort 时默认 audit_time desc；wait_hours 待审=now-create_time、已审结=audit_time-submit_time（表达式排序，空值最后）',
            // 2026-12-21 P0-3：三态「可过 / 不可过 / 需确认」
            'approve_state' => '每行三态（2026-12-21 由旧版 ProductAuditPrecheckService 口径移植，真源=通过闸门 ProductAuditGuardService::assertApprovable）：approvable 可过 / reject 不可过 / confirm 需确认；只读、不落库；成本判断已含「待审的新供货价」覆盖',
            'approve_state_rule' => '不可过 = 非待审(audit_status≠1) / 售价≤0 / 主图为空或格式异常 / 无可见规格 / 非议价商品缺1件档 / 缺成本；需确认 = 无阻断但负毛利（通过需逐件带 confirm_below_cost=1，批量一律不带→批量不可过）；可过 = 无阻断且非负毛利（单条与批量通过都不会 409）',
            'approve_state_filter' => 'state=approvable|reject|confirm 先按当前筛选下全量算三态、再内存筛选分页（total 与列表同源）；非法值 400',
            'approve_state_sort' => 'sort=state 可过优先：order=asc（缺省）= 可过→需确认→不可过，desc 反之；同档保持原等待次序稳定',
            'pass_summary' => '待审队列（status=1）顶层三态计数：{total,approvable,reject,confirm,batch_approvable}（按当前筛选下全部待审算，不只看当前页）；非待审队列不下发（null）',

            'audit_tab_counts' => '审核页签计数（tab_counts）：与列表同一 where 只去掉状态维度；pending+approved+rejected+draft = all（四个 audit_status 值互斥且穷尽 0–3）',
            'reject_reason' => 'reject_reason 仅在 audit_status=2（已驳回）时下发，已通过/重新提交后不残留历史驳回原因',
            'timezone' => V6Support::TZ,
            'missing' => 'null + degraded[]，禁止 0 兜底',
        ];
        // 2026-12-21：在售口径 / 分类筛选 / 分类树件数 / 合计行的口径声明收敛在 V6ProductCaliber，
        //   这里直接合并下发（同一份文案，避免文档与实现再次漂移）。
        foreach (V6ProductCaliber::lines() as $k => $v) {
            $out[$k] = $v;
        }
        return $out;
    }
}
