<?php
// +----------------------------------------------------------------------
// | 每食达：平台「商品管理」P1a 核心服务（2026-12-15）
// | 职责：
// |  - 列表/计数/质量汇总/筛选/排序/分页（实时口径：SKU/档位价/缺项/实时价格风险/SPU）
// |  - 只读详情（基础/图片/合规/SKU/档位价/内容/质量缺项/实时风险/SPU/最近日志）
// |  - 安全上下架（单条/批量≤100）：闸门 + SPU 同步 + 清缓存 + 日志 + 下架通知（v2→旧链兜底）
// |  - 草稿提交审核（批量≤100）：发布校验 + 存量合规白名单不适用 + 免审核自动通过上架
// |  - 删除已通过且已下架商品（1.0.273 追加；单条/批量≤100）：软删除 is_del=1/is_show=0 + SKU/SPU/缓存/日志（不物理删除/不通知）
// |  - 导出数据矩阵/xlsx（≤5000 行，超限截断）+ 质量分重算（≤500）
// |  - 日志统一写 meishida_sima_log：role=admin / uid=admin_id / action=manage_* / delete / delete_batch / payload.source=mer_admin
// | 复用：ProductPublishGuardService（可售/发布闸门与缺项口径）、ProductAuditConfig（审核开关）、
// |       QualityScoreService（质量分）、SpuRepository（SPU 同步）、NoticeDispatchService（v2 通知）、
// |       MerchantNoticeRepository（旧链站内信兜底）、ProductSchemaService（合规字段单一真源）。
// | 约束：不新增表/不改结构；只写 store_product、store_product_attr_value、meishida_product_ext、store_spu、meishida_sima_log、meishida_notice。
// | 说明：P1b（编辑/代录/批量改价/AI/导入 v2）可复用本服务的日志/通知/缓存/SPU/闸门能力，不在此实现。
// | B2（2026-12-16 V3 商品中心；只读增量，旧参数/旧字段语义不变，不改库）：
// |  - missing=cost（cost<=0/NULL）、missing=negative（负毛利，审核口径镜像 negativeProfitIssues）
// |  - counts.negative_profit / counts.deletable；行 negative_profit / tier_count；quality.mid(60-79)/high(>=80)
// |  - 负毛利用批量 SKU/档位 maps 纯计算（与 WorkbenchRepository 同源口径），不 N+1、不写库
// |  - tier_count：各可见 SKU 中启用档位（restaurant, status=1）条数的最大值；无可见 SKU 时为 0（与原型一致）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\MerchantNoticeRepository;
use app\common\repositories\store\product\SpuRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class ProductManageService
{
    const AUDIT_DRAFT = 0;
    const AUDIT_PENDING = 1;
    const AUDIT_REJECTED = 2;
    const AUDIT_APPROVED = 3;
    const AUDIT_NONE = -1;

    const STATUS_TEXT = [
        self::AUDIT_NONE => '无审核记录',
        self::AUDIT_DRAFT => '草稿',
        self::AUDIT_PENDING => '待审核',
        self::AUDIT_REJECTED => '已驳回',
        self::AUDIT_APPROVED => '已通过',
    ];

    /** 客户类型中文（与档位价模块一致） */
    const CUSTOMER_TYPE_TEXT = [
        'wholesale' => '二批',
        'chain' => '餐饮连锁',
        'restaurant' => '餐饮门店',
        'canteen' => '政企校食堂',
    ];

    // P0-3：approved = 已通过（在售+已下架）存量口径，供工作台/质量体检分层数字点进时对齐「可点条数」
    const ALLOWED_STATUS = ['', 'on', 'off', 'pending', 'rejected', 'draft', 'approved'];
    const ALLOWED_SORT = ['updated_desc', 'product_id_desc', 'price_asc', 'price_desc', 'stock_asc', 'quality_asc'];
    const ALLOWED_MISSING = ['', 'all', 'core', 'bar', 'origin', 'box', 'net', 'producer', 'license', 'packimg', 'image', 'sku', 'tier', 'compliance', 'odd_online', 'cost', 'negative', 'unscored'];
    const ALLOWED_PRICE_RISK = ['', '0', '1', '2'];

    const BATCH_LIMIT = 100;
    const SUBMIT_LIMIT = 100;
    const QUALITY_LIMIT = 500;
    const EXPORT_LIMIT = 5000;

    const DEFAULT_OFFLINE_REASON = '平台运营下架';

    /** 行风险标签展示顺序（契约 §4.3） */
    const FLAG_ORDER = ['no_sku', 'missing_tier', 'odd_online', 'no_image', 'price_le0', 'no_cost', 'below_cost', 'missing_compliance', 'spu_off'];

    /** 缺项 key → 中文名（导出「缺项」列/日志可读） */
    const MISSING_LABELS = [
        'box_spec' => '箱规',
        'net_content' => '净含量',
        'bar_code' => '69码',
        'shelf_life' => '保质期',
        'storage_temp' => '贮存条件',
        'storage' => '贮存条件',
        'exec_standard' => '执行标准',
        'origin' => '产地',
        'producer' => '生产商',
        'license_no' => 'SC证号',
        'packaging_image' => '包装图',
        'import_docs' => '进口单证',
        'image' => '主图',
        'sku' => '规格SKU',
        'tier' => '档位价',
    ];

    /** 导出 xlsx 表头（32 列；1.0.273 5+2 增「执行标准」；契约 §5.4.6） */
    const EXPORT_HEADERS = [
        '商品ID', '商品名称', '商户ID', '商户名称', '一级分类', '二级分类',
        '售价', '红线价(供货价)', '最低批发价', '市场价', '库存', '起批量', '单位',
        'SKU数', 'SPU状态', '69码', '箱规', '净含量', '保质期', '贮存条件', '执行标准', '产地',
        '是否进口', '生产商', 'SC证号', '包装图', '质量分', '价格风险',
        '审核状态', '上架状态', '缺项', '更新时间',
    ];

    /** 逻辑更新时间表达式（详见报告「契约偏差表」：生产 e.update_time 存在 DB 默认 UTC 与本地时间混用） */
    private const EXPR_LOGICAL_UPDATE = "GREATEST(COALESCE(e.update_time,'1000-01-01 00:00:00'),COALESCE(e.submit_time,'1000-01-01 00:00:00'),COALESCE(e.audit_time,'1000-01-01 00:00:00'),COALESCE(p.create_time,'1000-01-01 00:00:00'))";

    // ==================================================================
    // 列表
    // ==================================================================

    /**
     * 列表 + 计数 + 质量汇总 + caps（契约 §5.4.1）。
     * @param array $raw  原始 query 参数
     * @param array $caps 权限 caps（controller 计算）
     */
    public function listData(array $raw, array $caps = []): array
    {
        $filters = $this->parseFilters($raw);

        $candidates = $this->fetchEnriched($filters);
        $nonStatus = $this->applyNonStatusFilters($candidates, $filters);

        $counts = $this->buildCounts($nonStatus);
        $quality = $this->buildQuality($nonStatus);

        $statusRows = $this->filterByStatus($nonStatus, $filters['status']);
        $total = count($statusRows);
        $sorted = $this->sortRows($statusRows, $filters['sort']);

        $offset = ($filters['page'] - 1) * $filters['limit'];
        $pageRows = array_slice($sorted, $offset, $filters['limit']);

        $list = [];
        foreach ($pageRows as $row) {
            $list[] = $this->presentListRow($row);
        }

        return [
            'list' => $list,
            'total' => $total,
            'page' => $filters['page'],
            'limit' => $filters['limit'],
            'counts' => $counts,
            'quality' => $quality,
            'audit_enabled' => ProductAuditConfig::required(),
            'caps' => $caps,
            'updated_at' => $this->maxLogicalUpdate($statusRows),
        ];
    }

    /**
     * 解析/校验列表与导出共用筛选参数。
     * @throws ValidateException 非法 missing / quality_lt
     */
    public function parseFilters(array $raw): array
    {
        $status = $this->strParam($raw, 'status');
        if (!in_array($status, self::ALLOWED_STATUS, true)) {
            $status = '';
        }

        $keyword = trim($this->strParam($raw, 'keyword'));
        if (mb_strlen($keyword) > 60) {
            $keyword = mb_substr($keyword, 0, 60);
        }

        $merId = max(0, $this->intParam($raw, 'mer_id'));
        $cateId = max(0, $this->intParam($raw, 'cate_id'));

        $missing = $this->strParam($raw, 'missing');
        if ($missing !== '' && !in_array($missing, self::ALLOWED_MISSING, true)) {
            throw new ValidateException('不支持的缺项筛选：' . $missing);
        }

        $qualityRaw = $raw['quality_lt'] ?? 0;
        $qualityLt = is_scalar($qualityRaw) && $qualityRaw !== '' ? (int)$qualityRaw : 0;
        if ($qualityLt < 0 || $qualityLt > 100) {
            throw new ValidateException('质量分筛选范围应为 1–100');
        }

        $priceRisk = $this->strParam($raw, 'price_risk');
        if (!in_array($priceRisk, self::ALLOWED_PRICE_RISK, true)) {
            $priceRisk = '';
        }

        $sort = $this->strParam($raw, 'sort', 'updated_desc');
        if (!in_array($sort, self::ALLOWED_SORT, true)) {
            $sort = 'updated_desc';
        }

        $includeDemo = $this->intParam($raw, 'include_demo') === 1;

        $oddOnline = $this->intParam($raw, 'odd_online') === 1 || $missing === 'odd_online';

        $page = max(1, $this->intParam($raw, 'page', 1));
        $limitRaw = $this->intParam($raw, 'limit', 0);
        $limit = $limitRaw > 0 ? min(100, max(10, $limitRaw)) : 20;

        return [
            'status' => $status,
            'keyword' => $keyword,
            'mer_id' => $merId,
            'cate_id' => $cateId,
            'missing' => $missing,
            'quality_lt' => $qualityLt,
            'price_risk' => $priceRisk,
            'sort' => $sort,
            'include_demo' => $includeDemo,
            'odd_online' => $oddOnline,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * 查询候选商品（SQL 侧仅做 keyword / mer_id / cate_id / demo 过滤），并补全 SKU/档位价/SPU/缺项/风险。
     * 当前数据量（约 300 件）下 PHP 端补全 + 筛选可保证口径精确且无 N+1；导出上限 5000 行。
     */
    private function fetchEnriched(array $filters): array
    {
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
            ->leftJoin('store_category c1', 'c1.store_category_id = c.pid')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);

        // 默认排除演示商户（与 SP 列表一致）
        if (!$filters['include_demo']) {
            $q->where(function ($x) {
                $x->whereNull('m.mer_name')->whereOr('m.mer_name', 'not like', '演示%');
            });
        }

        $keyword = $filters['keyword'];
        if ($keyword !== '') {
            $kwId = ctype_digit($keyword) ? (int)$keyword : 0;
            $q->where(function ($x) use ($keyword, $kwId) {
                $x->whereLike('p.store_name', '%' . $keyword . '%')
                    ->whereOr('p.bar_code', 'like', '%' . $keyword . '%')
                    ->whereOr('m.mer_name', 'like', '%' . $keyword . '%');
                if ($kwId > 0) {
                    $x->whereOr('p.product_id', $kwId);
                }
            });
        }
        if ($filters['mer_id'] > 0) {
            $q->where('p.mer_id', $filters['mer_id']);
        }
        if ($filters['cate_id'] > 0) {
            $q->where('p.cate_id', $filters['cate_id']);
        }

        $fields = 'p.product_id,p.store_name,p.image,p.mer_id,m.mer_name,m.is_del AS mer_is_del,'
            . 'p.cate_id,c.cate_name,c1.cate_name AS cate1_name,'
            . 'p.price,p.cost,p.min_price,p.ot_price,p.stock,p.unit_name,p.bar_code,p.once_min_count,'
            . 'p.is_show,p.status,p.mer_status,p.is_used,p.is_price_negotiable,p.create_time,'
            . 'e.product_id AS ext_pid,e.audit_status,e.submit_time,e.audit_time,e.reject_reason,e.quality_score,'
            . 'e.box_spec,e.net_content,e.shelf_life,e.storage_temp,e.exec_standard,e.origin,e.is_import,e.producer,e.license_no,e.packaging_image,e.import_docs,'
            . 'e.update_time AS ext_update_time,' . self::EXPR_LOGICAL_UPDATE . ' AS logical_update';

        $rows = $q->field($fields)->order('p.product_id', 'asc')->select()->toArray();
        if (!$rows) {
            return [];
        }

        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (int)$r['product_id'];
        }

        // 可见 SKU（行数 + unique 集合 + 负毛利计算用 price/cost；B2 增量仅多读字段）
        $skuRows = Db::name('store_product_attr_value')->whereIn('product_id', $ids)->where('is_show', 1)
            ->field('product_id,`unique`,price,cost')->select()->toArray();
        $skuMap = [];
        foreach ($skuRows as $sr) {
            $pid = (int)$sr['product_id'];
            if (!isset($skuMap[$pid])) {
                $skuMap[$pid] = ['count' => 0, 'uniques' => [], 'rows' => []];
            }
            $skuMap[$pid]['count']++;
            $skuMap[$pid]['uniques'][(string)$sr['unique']] = true;
            $skuMap[$pid]['rows'][] = [
                'unique' => (string)$sr['unique'],
                'price' => (float)($sr['price'] ?? 0),
                'cost' => (float)($sr['cost'] ?? 0),
            ];
        }

        // 启用档位价（2026-12-16：按件数档位价，覆盖=存在启用的起订 1 件通用档）
        // B2：为计算负毛利读取全部启用档位价（原仅 min_qty=1）；覆盖集合仍只认 min_qty=1，语义不变。
        $tierRows = Db::name('product_tier_price')->whereIn('product_id', $ids)->where('status', 1)
            ->where('customer_type', 'restaurant')
            ->field('product_id,attr_unique,min_qty,price')->select()->toArray();
        $tierMap = [];
        $tierPriceMap = [];
        foreach ($tierRows as $tr) {
            $pid = (int)$tr['product_id'];
            $unique = (string)($tr['attr_unique'] ?? '');
            if ((int)($tr['min_qty'] ?? 0) === 1) {
                $tierMap[$pid][$unique] = true;
            }
            $tierPriceMap[$pid][$unique][] = ['price' => (float)($tr['price'] ?? 0)];
        }

        // SPU 状态（product_type=0/activity_id=0；任一在售=1，否则 0；无行=-1）
        $spuRows = Db::name('store_spu')->whereIn('product_id', $ids)->where('product_type', 0)->where('activity_id', 0)
            ->field('product_id,status')->select()->toArray();
        $spuMap = [];
        foreach ($spuRows as $sp) {
            $pid = (int)$sp['product_id'];
            if (!isset($spuMap[$pid])) {
                $spuMap[$pid] = -1;
            }
            if ((int)($sp['status'] ?? 0) === 1) {
                $spuMap[$pid] = 1;
            } elseif ($spuMap[$pid] === -1) {
                $spuMap[$pid] = 0;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->enrichRow($r, $skuMap, $tierMap, $tierPriceMap, $spuMap);
        }
        return $out;
    }

    /** 给单行补充计算字段（SKU/档位价/缺项/实时风险/SPU/flags/逻辑更新时间） */
    private function enrichRow(array $r, array $skuMap, array $tierMap, array $tierPriceMap, array $spuMap): array
    {
        $pid = (int)$r['product_id'];
        $extExists = ($r['ext_pid'] ?? null) !== null;
        $auditStatus = $extExists ? (int)($r['audit_status'] ?? 0) : self::AUDIT_NONE;

        $skuSet = $skuMap[$pid]['uniques'] ?? [];
        $skuCount = (int)($skuMap[$pid]['count'] ?? 0);
        $tierSet = $tierMap[$pid] ?? [];
        $skuRowsForPid = $skuMap[$pid]['rows'] ?? [];
        $tierPriceSetForPid = $tierPriceMap[$pid] ?? [];
        // B2：档位数（原型「N 档」；可见 SKU 维度的最大启用档位条数；无 SKU 取档位组最大值）
        $tierCount = $this->tierCount($skuSet, $tierPriceSetForPid);

        $price = (float)($r['price'] ?? 0);
        $cost = (float)($r['cost'] ?? 0);
        $minPrice = (float)($r['min_price'] ?? 0);
        $isShow = (int)($r['is_show'] ?? 0);

        $isTierRequired = ProductPublishGuardService::isTierRequired($r);
        $covered = 0;
        if ($isTierRequired && $skuCount > 0) {
            foreach ($skuSet as $u => $_v) {
                if (isset($tierSet[$u])) {
                    $covered++;
                }
            }
        }
        $missingTier = $isTierRequired && $skuCount > 0 && $covered < count($skuSet);

        $spuStatus = $spuMap[$pid] ?? self::AUDIT_NONE;

        // 实时价格风险（不读存储 e.price_risk）：2=低于红线；1=无红线价或售价低于最低批发价；0=正常
        $risk = 0;
        if ($cost > 0 && ($price < $cost || ($minPrice > 0 && $minPrice < $cost))) {
            $risk = 2;
        } elseif ($cost <= 0 || ($minPrice > 0 && $price < $minPrice)) {
            $risk = 1;
        }

        $missingCore = ProductPublishGuardService::missingCoreKeys($r, $r);
        $compGroups = ProductPublishGuardService::missingComplianceGroups($r);
        $missingComplianceKeys = array_values(array_unique(array_merge($compGroups['compliance'], $compGroups['conditional'])));
        $missingCompliance = !empty($missingComplianceKeys);
        // P0-3：主图为空或存成 JSON 数组串/非单图地址 → 都算「无图/主图异常」（与审核通过闸门同源）
        $noImage = ProductPublishGuardService::primaryImageIssue($r) !== null;

        $oddOnline = $auditStatus !== self::AUDIT_APPROVED && $isShow === 1;
        $noCost = $cost <= 0;
        $belowCost = $risk === 2;
        $priceLe0 = $price <= 0;
        $noSku = $skuCount <= 0;
        // spu_off：在售（is_show=1）但 SPU 非在售 → 对外可能不可见/异常；正常下架且 SPU=0 不误标
        $spuOff = $isShow === 1 && $spuStatus !== 1;
        // B2：负毛利（审核口径；纯计算，不查库）
        $negativeProfit = $this->isNegativeProfit($r, $skuRowsForPid, $tierPriceSetForPid);

        $facts = [
            'no_sku' => $noSku,
            'missing_tier' => $missingTier,
            'odd_online' => $oddOnline,
            'no_image' => $noImage,
            'price_le0' => $priceLe0,
            'no_cost' => $noCost,
            'below_cost' => $belowCost,
            'missing_compliance' => $missingCompliance,
            'spu_off' => $spuOff,
            'negative_profit' => $negativeProfit,
        ];
        $flags = [];
        foreach (self::FLAG_ORDER as $fk) {
            if (!empty($facts[$fk])) {
                $flags[] = $fk;
            }
        }

        $missingKeys = array_values(array_unique(array_merge(
            $missingCore,
            $missingComplianceKeys,
            $noImage ? ['image'] : [],
            $noSku ? ['sku'] : [],
            $missingTier ? ['tier'] : []
        )));
        $missingAll = !empty($missingCore) || $missingCompliance || $noImage || $noSku || $missingTier;

        $logicalUpdate = (string)($r['logical_update'] ?? '');
        if (strpos($logicalUpdate, '1000-01-01') === 0) {
            $logicalUpdate = '';
        }

        $merchantDeleted = (($r['mer_is_del'] ?? null) === null) || ((int)$r['mer_is_del'] === 1);

        return array_merge($r, [
            'audit_status' => $auditStatus,
            'audit_status_text' => self::STATUS_TEXT[$auditStatus] ?? '未知',
            'is_show' => $isShow,
            'shelf_text' => $isShow === 1 ? '在售' : '已下架',
            'merchant_deleted' => $merchantDeleted,
            'mer_name' => (string)($r['mer_name'] ?? ''),
            'cate_name' => (string)($r['cate_name'] ?? ''),
            'cate1_name' => (string)($r['cate1_name'] ?? ''),
            'submit_time' => (string)($r['submit_time'] ?? ''),
            'audit_time' => (string)($r['audit_time'] ?? ''),
            'reject_reason' => (string)($r['reject_reason'] ?? ''),
            'update_time' => $logicalUpdate,
            '_logical_update' => $logicalUpdate,
            '_price' => $price,
            '_cost' => $cost,
            '_min_price' => $minPrice,
            '_ot_price' => (float)($r['ot_price'] ?? 0),
            // P0-3：quality_score=0 一律视为「未评分」（QualityScoreService 基础分 40，合法评分不可能为 0）
            '_quality' => $extExists ? (int)($r['quality_score'] ?? 0) : 0,
            'quality_score' => $extExists ? (int)($r['quality_score'] ?? 0) : 0,
            'quality_scored' => $extExists && (int)($r['quality_score'] ?? 0) > 0,
            'price_risk' => $risk,
            // B2：负毛利（审核口径；行标签/禁批量通过用；approval 状态仍以 audit/lst|detail 为准）
            'negative_profit' => $negativeProfit,
            // 1.0.273 删除按钮资格：已通过（audit_status=3）且已下架（is_show=0）；前端仍须结合 caps.delete
            'can_delete' => ($auditStatus === self::AUDIT_APPROVED && $isShow === 0),
            'sku_count' => $skuCount,
            'tier_count' => $tierCount,
            'spu_status' => $spuStatus,
            'missing_tier' => $missingTier,
            'flags' => $flags,
            '_facts' => $facts,
            '_missing_core' => $missingCore,
            '_missing_compliance_keys' => $missingComplianceKeys,
            '_missing_keys' => $missingKeys,
            '_missing_all' => $missingAll,
        ]);
    }

    /**
     * 负毛利判定（B2 增量；与 ProductPublishGuardService::negativeProfitIssues 同口径，纯计算不查库）。
     * 口径：可见 SKU 成本>0（SKU 无成本回退商品 cost）且（对外批发价<成本 或 任一启用 restaurant 档位价<成本）；
     *       无可见 SKU 时按商品级 price/cost 兜底。
     *
     * @param array $r            商品行（含 price/cost）
     * @param array $skuRows      可见 SKU（unique/price/cost）
     * @param array $tierPriceMap attr_unique => [['price'=>float], ...]
     */
    private function isNegativeProfit(array $r, array $skuRows, array $tierPriceMap): bool
    {
        $productCost = (float)($r['cost'] ?? 0);
        if ($skuRows) {
            foreach ($skuRows as $s) {
                $unique = (string)($s['unique'] ?? '');
                $cost = (float)($s['cost'] ?? 0);
                if ($cost <= 0) {
                    $cost = $productCost;
                }
                if ($cost <= 0) {
                    continue;
                }
                $skuPrice = (float)($s['price'] ?? 0);
                if ($skuPrice > 0 && $skuPrice < $cost - 0.0001) {
                    return true;
                }
                $tiers = $tierPriceMap[$unique] ?? ($tierPriceMap[''] ?? []);
                foreach ($tiers as $t) {
                    $tp = (float)($t['price'] ?? 0);
                    if ($tp > 0 && $tp < $cost - 0.0001) {
                        return true;
                    }
                }
            }
            return false;
        }
        $price = (float)($r['price'] ?? 0);
        return $productCost > 0 && $price > 0 && $price < $productCost - 0.0001;
    }

    /**
     * 启用档位数（B2 增量；原型「档位 N 档」口径）：
     *  - 有可见 SKU：对每个可见 SKU unique 取启用档位条数（该 SKU 无专属档位时回退 attr_unique='' 通用档），取最大值；
     *  - 无可见 SKU：返回 0（「无规格」商品不展示档位数；与原型 skuCount=0 → tierCount=0 一致；
     *    生产 516/517 存在 attr_unique='' 的孤立档位行，仍按 0 档展示，缺项由 flags=no_sku 表达）。
     * 只统计 status=1 且 customer_type='restaurant' 的档位行（与负毛利/缺档位价同源）。
     *
     * @param array $skuUniques  可见 SKU unique 集合（unique => true）
     * @param array $tierPriceMap attr_unique => [['price'=>float], ...]
     */
    private function tierCount(array $skuUniques, array $tierPriceMap): int
    {
        $max = 0;
        if ($skuUniques) {
            foreach ($skuUniques as $u => $_v) {
                $cnt = count($tierPriceMap[$u] ?? ($tierPriceMap[''] ?? []));
                if ($cnt > $max) {
                    $max = $cnt;
                }
            }
            return $max;
        }
        return 0;
    }

    /** 应用「除状态外」的筛选：missing / quality_lt / price_risk / odd_online */
    private function applyNonStatusFilters(array $rows, array $filters): array
    {
        $out = [];
        foreach ($rows as $row) {
            // P0-3：质量低只统计「已评分且 < 阈值」；未评分(0) 单列，不再被「质量低」误收
            if ($filters['quality_lt'] > 0) {
                $q = (int)$row['_quality'];
                if ($q <= 0 || $q >= $filters['quality_lt']) {
                    continue;
                }
            }
            if ($filters['price_risk'] !== '' && (int)$row['price_risk'] !== (int)$filters['price_risk']) {
                continue;
            }
            if ($filters['odd_online'] && empty($row['_facts']['odd_online'])) {
                continue;
            }
            if ($filters['missing'] !== '' && !$this->matchesMissing($row, $filters['missing'])) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    private function matchesMissing(array $row, string $missing): bool
    {
        $facts = $row['_facts'] ?? [];
        switch ($missing) {
            case 'all':
                return !empty($row['_missing_all']);
            case 'core':
                return !empty($row['_missing_core']);
            case 'bar':
                return ProductPublishGuardService::isEmptyValue($row['bar_code'] ?? '');
            case 'origin':
                return ProductPublishGuardService::isEmptyValue($row['origin'] ?? '');
            case 'box':
                return ProductPublishGuardService::isEmptyValue($row['box_spec'] ?? '');
            case 'net':
                return ProductPublishGuardService::isEmptyValue($row['net_content'] ?? '');
            case 'producer':
                return ProductPublishGuardService::isEmptyValue($row['producer'] ?? '');
            case 'license':
                return ProductPublishGuardService::isEmptyValue($row['license_no'] ?? '');
            case 'packimg':
                return ProductPublishGuardService::isEmptyValue($row['packaging_image'] ?? '');
            case 'image':
                return !empty($facts['no_image']);
            case 'sku':
                return !empty($facts['no_sku']);
            case 'tier':
                return !empty($facts['missing_tier']);
            case 'compliance':
                return !empty($facts['missing_compliance']);
            case 'cost':
                return !empty($facts['no_cost']);
            case 'negative':
                return !empty($facts['negative_profit']);
            case 'unscored':
                // P0-3：未评分（quality_score=0 / 无扩展记录）
                return (int)($row['_quality'] ?? 0) <= 0;
            case 'odd_online':
                return !empty($facts['odd_online']);
            default:
                return true;
        }
    }

    private function filterByStatus(array $rows, string $status): array
    {
        if ($status === '') {
            return $rows;
        }
        $out = [];
        foreach ($rows as $row) {
            $st = (int)$row['audit_status'];
            $show = (int)$row['is_show'];
            $hit = false;
            switch ($status) {
                case 'on':
                    $hit = ($st === self::AUDIT_APPROVED && $show === 1);
                    break;
                case 'off':
                    $hit = ($st === self::AUDIT_APPROVED && $show === 0);
                    break;
                case 'approved':
                    // P0-3：已通过存量（在售 + 已下架），与工作台/质量体检「存量」主数字同集合
                    $hit = ($st === self::AUDIT_APPROVED);
                    break;
                case 'pending':
                    $hit = ($st === self::AUDIT_PENDING);
                    break;
                case 'rejected':
                    $hit = ($st === self::AUDIT_REJECTED);
                    break;
                case 'draft':
                    $hit = ($st === self::AUDIT_DRAFT || $st === self::AUDIT_NONE);
                    break;
            }
            if ($hit) {
                $out[] = $row;
            }
        }
        return $out;
    }

    private function sortRows(array $rows, string $sort): array
    {
        usort($rows, function ($a, $b) use ($sort) {
            $pidA = (int)$a['product_id'];
            $pidB = (int)$b['product_id'];
            switch ($sort) {
                case 'product_id_desc':
                    return $pidB <=> $pidA;
                case 'price_asc':
                    $c = $a['_price'] <=> $b['_price'];
                    return $c !== 0 ? $c : ($pidB <=> $pidA);
                case 'price_desc':
                    $c = $b['_price'] <=> $a['_price'];
                    return $c !== 0 ? $c : ($pidB <=> $pidA);
                case 'stock_asc':
                    $c = (int)$a['stock'] <=> (int)$b['stock'];
                    return $c !== 0 ? $c : ($pidB <=> $pidA);
                case 'quality_asc':
                    // P0-3：未评分(0) 排在最后，不冒充「质量最低」
                    $qa = (int)$a['_quality'];
                    $qb = (int)$b['_quality'];
                    if ($qa <= 0 && $qb <= 0) {
                        return $pidB <=> $pidA;
                    }
                    if ($qa <= 0) {
                        return 1;
                    }
                    if ($qb <= 0) {
                        return -1;
                    }
                    $c = $qa <=> $qb;
                    return $c !== 0 ? $c : ($pidB <=> $pidA);
                case 'updated_desc':
                default:
                    $c = strcmp((string)$b['_logical_update'], (string)$a['_logical_update']);
                    return $c !== 0 ? $c : ($pidB <=> $pidA);
            }
        });
        return $rows;
    }

    /** 状态/质量/风险计数（在「除 status 外筛选」后的集合上计算；all = 各状态之和） */
    private function buildCounts(array $rows): array
    {
        $counts = [
            'all' => 0,
            'on' => 0,
            'off' => 0,
            'pending' => 0,
            'rejected' => 0,
            'draft' => 0,
            'no_sku' => 0,
            'missing_compliance' => 0,
            'missing_tier' => 0,
            'no_cost' => 0,
            'no_image' => 0,
            'odd_online' => 0,
            'deletable' => 0,
            'negative_profit' => 0,
            // P0-3：质量未评分 / 已评分低分（均只按已评分统计）
            'unscored' => 0,
            'quality_low' => 0,
        ];
        foreach ($rows as $row) {
            $counts['all']++;
            $st = (int)$row['audit_status'];
            $show = (int)$row['is_show'];
            if ($st === self::AUDIT_APPROVED && $show === 1) {
                $counts['on']++;
            } elseif ($st === self::AUDIT_APPROVED && $show === 0) {
                $counts['off']++;
                // B2：可删 = 已通过且已下架（与 off 同集合；1.0.273 删除资格口径）
                $counts['deletable']++;
            } elseif ($st === self::AUDIT_PENDING) {
                $counts['pending']++;
            } elseif ($st === self::AUDIT_REJECTED) {
                $counts['rejected']++;
            } elseif ($st === self::AUDIT_DRAFT || $st === self::AUDIT_NONE) {
                $counts['draft']++;
            }
            $facts = $row['_facts'] ?? [];
            if (!empty($facts['no_sku'])) {
                $counts['no_sku']++;
            }
            if (!empty($facts['missing_compliance'])) {
                $counts['missing_compliance']++;
            }
            if (!empty($facts['missing_tier'])) {
                $counts['missing_tier']++;
            }
            if (!empty($facts['no_cost'])) {
                $counts['no_cost']++;
            }
            if (!empty($facts['no_image'])) {
                $counts['no_image']++;
            }
            if (!empty($facts['odd_online'])) {
                $counts['odd_online']++;
            }
            if (!empty($facts['negative_profit'])) {
                $counts['negative_profit']++;
            }
            $q = (int)($row['_quality'] ?? 0);
            if ($q <= 0) {
                $counts['unscored']++;
            } elseif ($q < 60) {
                $counts['quality_low']++;
            }
        }
        return $counts;
    }

    private function buildQuality(array $rows): array
    {
        $n = count($rows);
        if ($n === 0) {
            return ['avg' => null, 'below60' => 0, 'mid' => 0, 'high' => 0, 'scored' => 0, 'unscored' => 0, 'total' => 0, 'by_status' => []];
        }
        $sum = 0;
        $below = 0;
        $mid = 0;
        $high = 0;
        $scored = 0;
        $unscored = 0;
        // P0-3：按 在售/已下架/待审/驳回/草稿 分层统计（均分/分档只算已评分；未评分单列）
        $groups = [];
        foreach (['on', 'off', 'pending', 'rejected', 'draft'] as $gk) {
            $groups[$gk] = ['total' => 0, 'scored' => 0, 'unscored' => 0, 'sum' => 0, 'below60' => 0, 'mid' => 0, 'high' => 0, 'avg' => null];
        }
        foreach ($rows as $row) {
            $s = (int)$row['_quality'];
            $st = (int)($row['audit_status'] ?? -1);
            $show = (int)($row['is_show'] ?? 0);
            $gk = $st === self::AUDIT_APPROVED ? ($show === 1 ? 'on' : 'off') : ($st === self::AUDIT_PENDING ? 'pending' : ($st === self::AUDIT_REJECTED ? 'rejected' : 'draft'));
            $groups[$gk]['total']++;
            // P0-3：0=未评分 → 不进均分、不进低/中/高档，单独计数
            if ($s <= 0) {
                $unscored++;
                $groups[$gk]['unscored']++;
                continue;
            }
            $scored++;
            $sum += $s;
            $groups[$gk]['scored']++;
            $groups[$gk]['sum'] += $s;
            if ($s < 60) {
                $below++;
                $groups[$gk]['below60']++;
            } elseif ($s < 80) {
                $mid++;
                $groups[$gk]['mid']++;
            } else {
                $high++;
                $groups[$gk]['high']++;
            }
        }
        foreach ($groups as $gk => &$g) {
            $g['avg'] = $g['scored'] > 0 ? round($g['sum'] / $g['scored'], 1) : null;
            unset($g['sum']);
        }
        unset($g);
        // B2：保留 avg/below60/mid/high；P0-3：均分与三档只算已评分，另给 scored/unscored/total（无已评时 avg=null→页面显示「—」）
        return [
            'avg' => $scored > 0 ? round($sum / $scored, 1) : null,
            'below60' => $below,
            'mid' => $mid,
            'high' => $high,
            'scored' => $scored,
            'unscored' => $unscored,
            'total' => $n,
            'by_status' => $groups,
        ];
    }

    private function maxLogicalUpdate(array $rows): string
    {
        $max = '';
        foreach ($rows as $row) {
            $u = (string)($row['_logical_update'] ?? '');
            if ($u !== '' && strcmp($u, $max) > 0) {
                $max = $u;
            }
        }
        return $max !== '' ? $max : date('Y-m-d H:i:s');
    }

    /** 列表行输出（字段严格按契约 §5.4.1；金额两位小数字符串） */
    private function presentListRow(array $r): array
    {
        return [
            'product_id' => (int)$r['product_id'],
            'store_name' => (string)$r['store_name'],
            'image' => (string)$r['image'],
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => (string)$r['mer_name'],
            'merchant_deleted' => (bool)$r['merchant_deleted'],
            'cate_id' => (int)$r['cate_id'],
            'cate1_name' => (string)$r['cate1_name'],
            'cate_name' => (string)$r['cate_name'],
            'price' => number_format((float)$r['_price'], 2, '.', ''),
            'cost' => number_format((float)$r['_cost'], 2, '.', ''),
            'min_price' => number_format((float)$r['_min_price'], 2, '.', ''),
            'ot_price' => number_format((float)$r['_ot_price'], 2, '.', ''),
            'stock' => (int)$r['stock'],
            'unit_name' => (string)$r['unit_name'],
            'bar_code' => (string)$r['bar_code'],
            'exec_standard' => (string)($r['exec_standard'] ?? ''),
            'once_min_count' => (int)$r['once_min_count'],
            'audit_status' => (int)$r['audit_status'],
            'audit_status_text' => (string)$r['audit_status_text'],
            'is_show' => (int)$r['is_show'],
            'shelf_text' => (string)$r['shelf_text'],
            'submit_time' => (string)$r['submit_time'],
            'audit_time' => (string)$r['audit_time'],
            'update_time' => (string)$r['update_time'],
            'reject_reason' => (string)$r['reject_reason'],
            'quality_score' => (int)$r['quality_score'],
            'quality_scored' => (bool)($r['quality_scored'] ?? false),
            'price_risk' => (int)$r['price_risk'],
            'negative_profit' => (bool)($r['negative_profit'] ?? false),
            'can_delete' => (bool)($r['can_delete'] ?? false),
            'sku_count' => (int)$r['sku_count'],
            'tier_count' => (int)($r['tier_count'] ?? 0),
            'spu_status' => (int)$r['spu_status'],
            'missing_tier' => (bool)$r['missing_tier'],
            'flags' => array_values($r['flags']),
        ];
    }

    // ==================================================================
    // 详情
    // ==================================================================

    /**
     * 只读详情（契约 §5.4.2）。
     * @throws ValidateException 参数缺失 / 商品不存在
     */
    public function detailData(int $productId, array $caps = []): array
    {
        if ($productId <= 0) {
            throw new ValidateException('商品ID不能为空');
        }
        $p = Db::name('store_product')->alias('p')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
            ->leftJoin('store_category c1', 'c1.store_category_id = c.pid')
            ->where('p.product_id', $productId)
            ->where('p.is_del', 0)
            ->field('p.product_id,p.mer_id,p.store_name,p.store_info,p.keyword,p.bar_code,p.image,p.slider_image,'
                . 'p.cate_id,p.cate_code,p.unit_name,p.price,p.cost,p.min_price,p.ot_price,p.stock,p.once_min_count,'
                . 'p.is_show,p.status,p.mer_status,p.is_used,p.spec_type,p.is_price_negotiable,p.video_link,p.create_time,'
                . 'p.delivery_way,p.delivery_free,p.temp_id,p.pay_limit,p.once_max_count,p.price_negotiable_text,p.type,p.brand_id,'
                . 'm.mer_name,m.is_del AS mer_is_del,m.status AS mer_row_status,m.mer_state AS mer_row_state,'
                . 'c.cate_name,c1.cate_name AS cate1_name')
            ->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }

        $ext = Db::name('meishida_product_ext')->where('product_id', $productId)->find() ?: [];
        $extExists = !empty($ext);
        $auditStatus = $extExists ? (int)($ext['audit_status'] ?? 0) : self::AUDIT_NONE;
        // 1.0.274 P2：可编辑自定义规格标记（只读回显；旧非标规格不会被写入该标记，仍按旧规格只读）
        $customSpecs = \app\common\repositories\meishida\MerchantProductRepository::decodeCustomSpecs($ext['custom_specs'] ?? '');

        $specs = Db::name('store_product_attr')->where('product_id', $productId)
            ->field('attr_name,attr_values')->select()->toArray();

        $skuRows = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->field('value_id,sku,`unique`,detail,price,cost,ot_price,stock,bar_code,image,weight,volume,is_default_select,is_show')
            ->order('value_id', 'asc')->select()->toArray();
        $skus = [];
        $uniqueToIndex = [];
        foreach ($skuRows as $si => $s) {
            $skuDetail = [];
            $rawDetail = $s['detail'] ?? '';
            if (is_string($rawDetail) && trim($rawDetail) !== '') {
                $decoded = json_decode($rawDetail, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $dv) {
                        $dv = is_array($dv) ? ($dv['value'] ?? '') : $dv;
                        $dv = is_scalar($dv) ? trim((string)$dv) : '';
                        if ($dv !== '') {
                            $skuDetail[] = $dv;
                        }
                    }
                }
            }
            if (!$skuDetail && (string)($s['sku'] ?? '') !== '') {
                foreach (explode(',', (string)$s['sku']) as $dv) {
                    $dv = trim($dv);
                    if ($dv !== '') {
                        $skuDetail[] = $dv;
                    }
                }
            }
            $uniqueToIndex[(string)($s['unique'] ?? '')] = $si;
            $skus[] = [
                'value_id' => (int)$s['value_id'],
                'sku_index' => $si,
                'sku' => (string)($s['sku'] ?? ''),
                'unique' => (string)($s['unique'] ?? ''),
                'detail' => $skuDetail,
                'price' => number_format((float)($s['price'] ?? 0), 2, '.', ''),
                'cost' => number_format((float)($s['cost'] ?? 0), 2, '.', ''),
                'ot_price' => number_format((float)($s['ot_price'] ?? 0), 2, '.', ''),
                'stock' => (int)($s['stock'] ?? 0),
                'bar_code' => (string)($s['bar_code'] ?? ''),
                'image' => (string)($s['image'] ?? ''),
                'weight' => (float)($s['weight'] ?? 0),
                'volume' => (float)($s['volume'] ?? 0),
                'is_default_select' => (int)($s['is_default_select'] ?? 0),
                'is_show' => (int)($s['is_show'] ?? 0),
            ];
        }

        $tierRows = Db::name('product_tier_price')->where('product_id', $productId)->where('status', 1)
            ->where('customer_type', 'restaurant')
            ->field('attr_unique,customer_type,min_qty,price')
            ->order('attr_unique', 'asc')->order('min_qty', 'asc')
            ->select()->toArray();
        $tiers = [];
        foreach ($tierRows as $t) {
            $ct = (string)($t['customer_type'] ?? '');
            $tu = (string)($t['attr_unique'] ?? '');
            $tiers[] = [
                'attr_unique' => $tu,
                'sku_unique' => $tu,
                'sku_index' => $uniqueToIndex[$tu] ?? -1,
                'customer_type' => $ct,
                'customer_type_text' => '按件数',
                'min_qty' => (int)($t['min_qty'] ?? 1),
                'price' => number_format((float)($t['price'] ?? 0), 2, '.', ''),
            ];
        }

        $content = (string)Db::name('store_product_content')->where('product_id', $productId)->value('content');
        $contentText = '';
        if ($content !== '') {
            $contentText = trim((string)preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($content, ENT_QUOTES, 'UTF-8'))));
            $contentText = mb_substr($contentText, 0, 3000);
        }
        // P1b-2a：编辑表单回显用（保留换行；≤2000 字），P1a 的 content_text 口径保持不变
        $contentLines = '';
        if ($content !== '') {
            $tmp = preg_replace('#<br\s*/?>#i', "\n", $content);
            $tmp = preg_replace('#</p\s*>#i', "\n", (string)$tmp);
            $tmp = html_entity_decode(strip_tags((string)$tmp), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $lines = [];
            foreach (preg_split('/\r\n|\r|\n/', $tmp) as $ln) {
                $ln = trim($ln);
                if ($ln !== '') {
                    $lines[] = $ln;
                }
            }
            $contentLines = mb_substr(implode("\n", $lines), 0, 2000);
        }

        // 缺项/质量分组（与列表/导出口径一致）
        $stats = ProductPublishGuardService::skuStats($productId, $p);
        $groups = ProductPublishGuardService::missingQualityGroups($p, $ext, $stats['sku_count'], $stats['missing_tier']);
        $missing = ProductPublishGuardService::flattenQualityMissing($groups);

        $extOut = [];
        foreach (['box_spec', 'net_content', 'shelf_life', 'storage_temp', 'origin', 'is_import', 'producer',
                     'license_no', 'packaging_image', 'import_docs', 'variety', 'brand_name', 'standard_no',
                     'exec_standard', 'glaze_rate'] as $ek) {
            $extOut[$ek] = ($ek === 'is_import')
                ? (int)($ext[$ek] ?? 0)
                : (string)($ext[$ek] ?? '');
        }
        // 1.0.273 5+2：合规 DTO（read 暴露 compliance.storage/exec_standard/box_spec；旧字段 storage_temp 仍保留在 ext）
        $complianceOut = [
            'net_content' => (string)($ext['net_content'] ?? ''),
            'shelf_life' => (string)($ext['shelf_life'] ?? ''),
            'storage' => (string)($ext['storage_temp'] ?? ''),
            'storage_temp' => (string)($ext['storage_temp'] ?? ''),
            'exec_standard' => (string)($ext['exec_standard'] ?? ''),
            'origin' => (string)($ext['origin'] ?? ''),
            'is_import' => (int)($ext['is_import'] ?? 0) === 1 ? 1 : 0,
            'import_docs' => (string)($ext['import_docs'] ?? ''),
            'producer' => (string)($ext['producer'] ?? ''),
            'license_no' => (string)($ext['license_no'] ?? ''),
            'packaging_image' => (string)($ext['packaging_image'] ?? ''),
            'box_spec' => (string)($ext['box_spec'] ?? ''),
        ];

        $spu = $this->spuInfo($productId);

        // 最近审核记录（sima_log product_review_*，不含 payload 明细对外仅给结果/原因）
        $lastAudit = null;
        $reviewLog = Db::name('meishida_sima_log')->where('product_id', $productId)
            ->where('action', 'like', 'product_review_%')->order('log_id', 'desc')->find();
        if ($reviewLog) {
            $payload = [];
            if (!empty($reviewLog['payload'])) {
                $decoded = json_decode((string)$reviewLog['payload'], true);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            }
            $act = (string)$reviewLog['action'];
            $lastAudit = [
                'action' => $act,
                'result' => $act === 'product_review_approve' ? '通过' : ($act === 'product_review_reject' ? '驳回' : ''),
                'role' => (string)$reviewLog['role'],
                'time' => (string)($reviewLog['create_time'] ?? ''),
                'reason' => (string)($payload['reason'] ?? ''),
            ];
        }

        $logRows = Db::name('meishida_sima_log')->where('product_id', $productId)
            ->field('action,role,create_time')->order('log_id', 'desc')->limit(10)->select()->toArray();
        $logs = [];
        foreach ($logRows as $lg) {
            $logs[] = [
                'action' => (string)$lg['action'],
                'role' => (string)$lg['role'],
                'time' => (string)($lg['create_time'] ?? ''),
            ];
        }

        $merchantDeleted = (($p['mer_is_del'] ?? null) === null) || ((int)$p['mer_is_del'] === 1);

        // ---------------- P1b-2a 编辑/代录回显扩展（只增不改 P1a 既有键） ----------------
        $cateIdCur = (int)($p['cate_id'] ?? 0);
        $cateCodeCur = trim((string)($p['cate_code'] ?? ''));
        $cateV3 = null;
        if ($cateCodeCur !== '') {
            $v3Row = \app\common\services\meishida\ProductAgentService::cateDefRow($cateCodeCur);
            if ($v3Row) {
                $parentName = '';
                try {
                    $parentName = (string)Db::table('msd_cate_def')->where('code', (string)$v3Row['parent_code'])->value('name');
                } catch (\Throwable $e) {
                }
                $cateV3 = [
                    'code' => (string)$v3Row['code'],
                    'name' => (string)$v3Row['name'],
                    'parent_code' => (string)$v3Row['parent_code'],
                    'parent_name' => $parentName,
                ];
            }
        }
        $deliveryWay = [];
        $dwRaw = trim((string)($p['delivery_way'] ?? ''));
        if ($dwRaw !== '') {
            foreach (explode(',', $dwRaw) as $dv) {
                $dv = (int)trim($dv);
                if (in_array($dv, [1, 2, 3], true) && !in_array($dv, $deliveryWay, true)) {
                    $deliveryWay[] = $dv;
                }
            }
        }
        $pnt = [];
        $pntRaw = trim((string)($p['price_negotiable_text'] ?? ''));
        if ($pntRaw !== '') {
            $dec = json_decode($pntRaw, true);
            if (is_array($dec)) {
                foreach ($dec as $v) {
                    if (is_scalar($v) && trim((string)$v) !== '') {
                        $pnt[] = trim((string)$v);
                    }
                }
            }
        }
        $attrForm = [];
        foreach ($specs as $sp) {
            $d = [];
            foreach (explode('-!-', (string)($sp['attr_values'] ?? '')) as $v) {
                $v = trim($v);
                if ($v !== '') {
                    $d[] = ['value' => $v];
                }
            }
            $attrForm[] = ['value' => (string)($sp['attr_name'] ?? ''), 'detail' => $d];
        }
        $attrsSaved = \app\common\services\meishida\ProductAgentService::savedAttrValues($productId);
        $isImportCur = (int)($ext['is_import'] ?? 0) === 1 ? 1 : 0;
        $attrTpl = \app\common\services\meishida\ProductAgentService::attrTplFor($cateIdCur, $productId, ['is_import' => $isImportCur]);
        $attrTpl['saved'] = $attrsSaved;
        $cateMapSuggest = \app\common\services\meishida\ProductAgentService::cateMapSuggest($cateIdCur, $cateCodeCur);
        $merchantObj = [
            'mer_id' => (int)($p['mer_id'] ?? 0),
            'mer_name' => (string)($p['mer_name'] ?? ''),
            'status' => (int)($p['mer_row_status'] ?? 0),
            'mer_state' => (int)($p['mer_row_state'] ?? 0),
            'is_del' => (int)($p['mer_is_del'] ?? 0),
            'enabled' => ((int)($p['mer_row_status'] ?? 0) === 1 && (int)($p['mer_row_state'] ?? 0) === 1 && (int)($p['mer_is_del'] ?? 0) === 0),
        ];
        $productParams = [
            'advantage' => (string)($ext['product_advantage'] ?? ''),
            'fit_store' => (string)($ext['fit_store'] ?? ''),
            'recommend' => (string)($ext['recommend_way'] ?? ''),
        ];
        $agentInfo = $this->agentInfo($productId);
        $auditEnabled = ProductAuditConfig::required();

        return [
            'product' => [
                'product_id' => (int)$p['product_id'],
                'store_name' => (string)($p['store_name'] ?? ''),
                'store_info' => (string)($p['store_info'] ?? ''),
                'keyword' => (string)($p['keyword'] ?? ''),
                'image' => (string)($p['image'] ?? ''),
                'images' => $this->parseImageList($p['image'] ?? '', $p['slider_image'] ?? ''),
                'cate_id' => (int)($p['cate_id'] ?? 0),
                'cate_code' => (string)($p['cate_code'] ?? ''),
                'cate_name' => (string)($p['cate_name'] ?? ''),
                'cate1_name' => (string)($p['cate1_name'] ?? ''),
                'mer_id' => (int)($p['mer_id'] ?? 0),
                'mer_name' => (string)($p['mer_name'] ?? ''),
                'merchant_deleted' => $merchantDeleted,
                'price' => number_format((float)($p['price'] ?? 0), 2, '.', ''),
                'cost' => number_format((float)($p['cost'] ?? 0), 2, '.', ''),
                'min_price' => number_format((float)($p['min_price'] ?? 0), 2, '.', ''),
                'ot_price' => number_format((float)($p['ot_price'] ?? 0), 2, '.', ''),
                'stock' => (int)($p['stock'] ?? 0),
                'unit_name' => (string)($p['unit_name'] ?? ''),
                'bar_code' => (string)($p['bar_code'] ?? ''),
                'once_min_count' => (int)($p['once_min_count'] ?? 0),
                'is_show' => (int)($p['is_show'] ?? 0),
                'status' => (int)($p['status'] ?? 0),
                'mer_status' => (int)($p['mer_status'] ?? 0),
                'is_used' => (int)($p['is_used'] ?? 0),
                'spec_type' => (int)($p['spec_type'] ?? 0),
                'is_price_negotiable' => (int)($p['is_price_negotiable'] ?? 0),
                'video_link' => (string)($p['video_link'] ?? ''),
                'create_time' => (string)($p['create_time'] ?? ''),
                // ---- P1b-2a 新增（回显/编辑表单） ----
                'delivery_way' => $deliveryWay,
                'delivery_free' => (int)($p['delivery_free'] ?? 0),
                'temp_id' => (int)($p['temp_id'] ?? 0),
                'pay_limit' => (int)($p['pay_limit'] ?? 0),
                'once_max_count' => (int)($p['once_max_count'] ?? 0),
                'price_negotiable_text' => $pnt,
                'video_cover' => (string)($ext['video_cover'] ?? ''),
                'product_params' => $productParams,
                'compliance' => $complianceOut,
                'attr' => $attrForm,
                'type' => (int)($p['type'] ?? 0),
                'brand_id' => (int)($p['brand_id'] ?? 0),
                'cate_v3' => $cateV3,
                'merchant' => $merchantObj,
                // 1.0.274 P2：可编辑自定义规格标记（数组；旧非标不在此列）
                'custom_specs' => $customSpecs,
            ],
            'audit' => [
                'audit_status' => $auditStatus,
                'status_text' => self::STATUS_TEXT[$auditStatus] ?? '未知',
                'submit_time' => (string)($ext['submit_time'] ?? ''),
                'audit_time' => (string)($ext['audit_time'] ?? ''),
                'reject_reason' => (string)($ext['reject_reason'] ?? ''),
                'quality_score' => $extExists ? (int)($ext['quality_score'] ?? 0) : 0,
                'price_risk' => $this->priceRiskFor($p),
                'last_audit' => $lastAudit,
            ],
            'ext' => $extOut,
            'compliance' => $complianceOut,
            'specs' => $specs,
            'skus' => $skus,
            'tiers' => $tiers,
            // 1.0.274 P2：可编辑自定义规格标记（顶层同步，供管理端回显/后续扩展）
            'custom_specs' => $customSpecs,
            'content_text' => $contentText,
            'quality' => [
                'score' => $extExists ? (int)($ext['quality_score'] ?? 0) : 0,
                'unscored' => !$extExists || (int)($ext['quality_score'] ?? 0) <= 0,
                'missing' => $missing,
                'missing_groups' => $groups,
            ],
            'spu' => $spu,
            'logs' => $logs,
            'caps' => $caps,
            // ---- P1b-2a 新增（编辑/代录回显） ----
            'attrs_saved' => $attrsSaved,
            'attr_tpl' => $attrTpl,
            'cate_map_suggest' => $cateMapSuggest,
            'agent' => $agentInfo,
            'audit_enabled' => $auditEnabled,
            'content_text_lines' => $contentLines,
        ];
    }

    /** P1b-2a：代录人/最近编辑（sima_log manage_create / manage_update 等） */
    private function agentInfo(int $productId): array
    {
        $out = [
            'created_by_admin_id' => 0,
            'created_by_admin_name' => '',
            'created_time' => '',
            'source' => '',
            'last_editor_admin_id' => 0,
            'last_editor_admin_name' => '',
            'last_editor_time' => '',
            'last_action' => '',
        ];
        try {
            $createLog = Db::name('meishida_sima_log')->where('product_id', $productId)
                ->where('action', 'manage_create')->order('log_id', 'desc')->find();
            if ($createLog) {
                $payload = json_decode((string)($createLog['payload'] ?? ''), true);
                $payload = is_array($payload) ? $payload : [];
                $aid = (int)($createLog['uid'] ?? 0);
                $out['created_by_admin_id'] = $aid;
                $out['created_by_admin_name'] = \app\common\services\meishida\ProductAgentService::adminName($aid);
                $out['created_time'] = (string)($createLog['create_time'] ?? '');
                $out['source'] = (string)($payload['source'] ?? '');
            }
            $last = Db::name('meishida_sima_log')->where('product_id', $productId)
                ->whereIn('action', ['manage_create', 'manage_update', 'manage_submit', 'manage_force_approve'])
                ->order('log_id', 'desc')->find();
            if ($last) {
                $aid = (int)($last['uid'] ?? 0);
                $out['last_editor_admin_id'] = $aid;
                $out['last_editor_admin_name'] = \app\common\services\meishida\ProductAgentService::adminName($aid);
                $out['last_editor_time'] = (string)($last['create_time'] ?? '');
                $out['last_action'] = (string)($last['action'] ?? '');
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 主图 + slider_image（JSON 数组或逗号串）去重列表 */
    private function parseImageList($image, $slider): array
    {
        $out = [];
        $push = function ($u) use (&$out) {
            $u = trim((string)$u);
            if ($u !== '' && !in_array($u, $out, true)) {
                $out[] = $u;
            }
        };
        $push($image);
        $slider = trim((string)$slider);
        if ($slider !== '') {
            $arr = null;
            if ($slider[0] === '[') {
                $decoded = json_decode($slider, true);
                if (is_array($decoded)) {
                    $arr = $decoded;
                }
            }
            if ($arr === null) {
                $arr = explode(',', $slider);
            }
            foreach ($arr as $u) {
                if (is_string($u)) {
                    $push($u);
                }
            }
        }
        return $out;
    }

    private function priceRiskFor(array $product): int
    {
        $price = (float)($product['price'] ?? 0);
        $cost = (float)($product['cost'] ?? 0);
        $minPrice = (float)($product['min_price'] ?? 0);
        if ($cost > 0 && ($price < $cost || ($minPrice > 0 && $minPrice < $cost))) {
            return 2;
        }
        if ($cost <= 0 || ($minPrice > 0 && $price < $minPrice)) {
            return 1;
        }
        return 0;
    }

    // ==================================================================
    // 上下架
    // ==================================================================

    /**
     * 单条上/下架（契约 §5.4.3）。
     * @param array $raw     {product_id, is_show, reason?}
     * @param int   $adminId 管理员 ID
     * @return array{message:string,data:array}
     */
    public function shelf(array $raw, int $adminId): array
    {
        $pid = $this->intParam($raw, 'product_id');
        if ($pid <= 0) {
            throw new ValidateException('参数错误');
        }
        $isShowRaw = $raw['is_show'] ?? null;
        if (!is_scalar($isShowRaw) || !in_array((string)$isShowRaw, ['0', '1'], true)) {
            throw new ValidateException('参数错误');
        }
        $isShow = (int)$isShowRaw;
        $reason = $this->normalizeOfflineReason($raw['reason'] ?? '');

        $data = $this->doShelf($pid, $isShow, $reason, $adminId, []);
        return [
            'message' => $isShow === 1 ? '已上架' : '已下架',
            'data' => $data,
        ];
    }

    /**
     * 批量上/下架（契约 §5.4.4；P1a 仅 show|hide，≤100 条）。
     * @param array $raw     {ids: [], op: 'show'|'hide', reason?}
     * @param int   $adminId
     * @return array{message:string,data:array}
     */
    public function batch(array $raw, int $adminId): array
    {
        $ids = $this->normalizeIds($raw['ids'] ?? []);
        if (!$ids) {
            throw new ValidateException('请先勾选商品');
        }
        if (count($ids) > self::BATCH_LIMIT) {
            throw new ValidateException('单次最多处理 ' . self::BATCH_LIMIT . ' 条');
        }
        $op = $this->strParam($raw, 'op');
        if (!in_array($op, ['show', 'hide'], true)) {
            throw new ValidateException('不支持的操作');
        }
        $isShow = $op === 'show' ? 1 : 0;
        $reason = $this->normalizeOfflineReason($raw['reason'] ?? '');
        $batchId = 'b' . date('YmdHis') . substr(md5(uniqid('', true)), 0, 6);
        $logAction = $op === 'show' ? 'manage_batch_show' : 'manage_batch_hide';

        $success = [];
        $failed = [];
        $changed = [];
        $unchanged = [];

        foreach ($ids as $id) {
            try {
                $res = $this->doShelf($id, $isShow, $reason, $adminId, [
                    'batch_id' => $batchId,
                    'op' => $op,
                    'log_action' => $logAction,
                ]);
                $success[] = $id;
                if (!empty($res['changed'])) {
                    $changed[] = $id;
                } else {
                    $unchanged[] = $id;
                }
            } catch (\Throwable $e) {
                $failed[] = ['id' => $id, 'message' => $e->getMessage()];
                // 失败项也留痕（只读原因，不写业务表）
                $this->logAction($adminId, $logAction, $id, [
                    'batch_id' => $batchId,
                    'op' => $op,
                    'result' => 'failed',
                    'message' => mb_substr($e->getMessage(), 0, 120),
                    'source' => 'mer_admin',
                ]);
            }
        }

        $this->logAction($adminId, 'manage_batch', 0, [
            'batch_id' => $batchId,
            'op' => $op,
            'total' => count($ids),
            'success' => count($success),
            'failed' => count($failed),
            'changed' => count($changed),
            'unchanged' => count($unchanged),
            'source' => 'mer_admin',
        ]);

        return [
            'message' => '已处理 ' . count($ids) . ' 条',
            'data' => [
                'total' => count($ids),
                'success' => $success,
                'failed' => $failed,
                'changed' => $changed,
                'unchanged' => $unchanged,
            ],
        ];
    }

    /**
     * 删除已通过且已下架商品（1.0.273 老板追加；软删除，不物理删除）。
     * 资格：is_del=0 AND audit_status=3（已通过）AND is_show=0（已下架）；在售/待审1/驳回2/草稿0 均拒绝（failed 可读原因）。
     * 单删 {product_id, reason?}；批删 {ids:[...], reason?}；单次≤100；逐条独立事务校验，不整批回滚/不误删。
     * 幂等：不存在/已删除 → skipped/unchanged（不算 failed）；成功项写日志 action=delete（操作人/原因/时间/快照）。
     * @return array{message:string,data:array}
     */
    public function delete(array $raw, int $adminId): array
    {
        $isBatch = array_key_exists('ids', $raw) && $raw['ids'] !== null && $raw['ids'] !== '' && $raw['ids'] !== [];
        $ids = $this->normalizeIds($raw['ids'] ?? ($raw['product_id'] ?? []));
        if (!$ids) {
            throw new ValidateException($isBatch ? '请先勾选要删除的商品' : '参数错误：缺少 product_id');
        }
        if (count($ids) > self::BATCH_LIMIT) {
            throw new ValidateException('单次最多删除 ' . self::BATCH_LIMIT . ' 条');
        }
        $reason = $this->normalizeDeleteReason($raw['reason'] ?? '');
        $batchId = $isBatch ? ('d' . date('YmdHis') . substr(md5(uniqid('', true)), 0, 6)) : '';

        $success = [];
        $failed = [];
        $skipped = [];
        $skippedDetail = [];
        foreach ($ids as $id) {
            try {
                $res = $this->doDelete($id, $reason, $adminId, $batchId);
                if (!empty($res['deleted'])) {
                    $success[] = $id;
                } else {
                    $skipped[] = $id;
                    $skippedDetail[] = ['id' => $id, 'message' => (string)($res['message'] ?? '已跳过')];
                }
            } catch (\Throwable $e) {
                $failed[] = ['id' => $id, 'message' => $e->getMessage()];
            }
        }

        if ($isBatch) {
            $this->logAction($adminId, 'delete_batch', 0, [
                'batch_id' => $batchId,
                'total' => count($ids),
                'success' => count($success),
                'failed' => count($failed),
                'skipped' => count($skipped),
                'reason' => $reason,
                'source' => 'mer_admin',
            ]);
        }

        $ok = count($success);
        $fail = count($failed);
        $skip = count($skipped);
        if ($ok > 0 && $fail === 0 && $skip === 0) {
            $message = '已删除 ' . $ok . ' 条';
        } elseif ($ok > 0) {
            $message = '已删除 ' . $ok . ' 条，失败 ' . $fail . ' 条，跳过 ' . $skip . ' 条';
        } elseif ($fail > 0) {
            $message = '删除失败：' . (string)$failed[0]['message'];
        } else {
            $message = '商品不存在或已删除，已跳过';
        }
        return [
            'message' => $message,
            'data' => [
                'total' => count($ids),
                'success' => $success,
                'failed' => $failed,
                'skipped' => $skipped,
                'unchanged' => $skipped,
                'skipped_detail' => $skippedDetail,
            ],
        ];
    }

    /**
     * 删除核心（单条/批量共用）：逐条事务内复核资格+软删除；提交后 SPU/缓存/日志（不通知商户）。
     * 不物理删除：保留 store_product 行、ext、档位价、SKU、订单/财务关联等历史数据；仅 is_del=1/is_show=0 + SKU is_show=0。
     * @return array{deleted:bool,message?:string,product_id?:int,sku_count?:int,spu_status?:int}
     */
    private function doDelete(int $pid, string $reason, int $adminId, string $batchId = ''): array
    {
        $now = date('Y-m-d H:i:s');
        $tx = Db::transaction(function () use ($pid, $now) {
            $p = Db::name('store_product')->where('product_id', $pid)->find();
            if (!$p) {
                return ['deleted' => false, 'message' => '商品不存在，已跳过'];
            }
            if ((int)($p['is_del'] ?? 0) === 1) {
                return ['deleted' => false, 'message' => '商品已删除，已跳过'];
            }
            $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
            $auditStatus = $ext ? (int)($ext['audit_status'] ?? 0) : self::AUDIT_DRAFT;
            $isShow = (int)($p['is_show'] ?? 0);
            if ($isShow === 1) {
                throw new ValidateException('商品在售，请先下架后再删除');
            }
            if ($auditStatus === self::AUDIT_PENDING) {
                throw new ValidateException('待审核商品不允许删除');
            }
            if ($auditStatus === self::AUDIT_REJECTED) {
                throw new ValidateException('已驳回商品不允许删除');
            }
            if ($auditStatus === self::AUDIT_DRAFT) {
                throw new ValidateException('草稿商品不允许删除');
            }
            if ($auditStatus !== self::AUDIT_APPROVED) {
                throw new ValidateException('仅已通过且已下架的商品允许删除');
            }
            $stats = ProductPublishGuardService::skuStats($pid, $p);
            // 条件更新防并发：仍须 is_del=0 且 is_show=0；只更新软删除标记（不物理删除）
            $affected = Db::name('store_product')->where('product_id', $pid)
                ->where('is_del', 0)->where('is_show', 0)
                ->update(['is_del' => 1, 'is_show' => 0]);
            if ((int)$affected === 0) {
                throw new ValidateException('商品状态已变化，请刷新后重试');
            }
            // SKU 同步隐藏（保留 SKU 行/价格/成本/规格等历史数据）
            Db::name('store_product_attr_value')->where('product_id', $pid)->update(['is_show' => 0]);
            // 1.0.273 5+2 新端标记（缓存）随删除清理；不涉及 DB 结构
            try {
                Cache::delete('msd_comp52_' . $pid);
            } catch (\Throwable $e) {
            }
            return [
                'deleted' => true,
                'product' => $p,
                'audit_status' => $auditStatus,
                'sku_count' => (int)$stats['sku_count'],
            ];
        });

        if (empty($tx['deleted'])) {
            return $tx;
        }

        // 提交后副作用（失败只记日志，不回滚 DB）：SPU 置非在售 → 清商品缓存 → 写操作日志；不发商户通知
        $this->syncSpu($pid);
        $this->clearProductCache($pid);
        try {
            Cache::delete('_get_content' . $pid);
        } catch (\Throwable $e) {
        }
        $p = $tx['product'];
        $payload = [
            'result' => 'deleted',
            'reason' => $reason,
            'deleted_at' => $now,
            'audit_status' => (int)$tx['audit_status'],
            'is_show' => 0,
            'is_del' => 1,
            'snapshot' => [
                'product_id' => (int)($p['product_id'] ?? $pid),
                'store_name' => (string)($p['store_name'] ?? ''),
                'mer_id' => (int)($p['mer_id'] ?? 0),
                'price' => (string)($p['price'] ?? ''),
                'cost' => (string)($p['cost'] ?? ''),
                'stock' => (int)($p['stock'] ?? 0),
                'audit_status' => (int)$tx['audit_status'],
                'sku_count' => (int)$tx['sku_count'],
                'deleted_at' => $now,
            ],
            'source' => 'mer_admin',
        ];
        if ($batchId !== '') {
            $payload['batch_id'] = $batchId;
        }
        $this->logAction($adminId, 'delete', $pid, $payload);
        return [
            'deleted' => true,
            'product_id' => $pid,
            'sku_count' => (int)$tx['sku_count'],
            'spu_status' => $this->spuStatus($pid),
        ];
    }

    /**
     * 上/下架核心（单条/批量共用）：事务内校验+落库；提交后 SPU/缓存/日志/通知。
     * @param array $opts ['batch_id'=>string, 'op'=>string, 'log_action'=>string]（空=单条）
     * @return array{product_id:int,is_show:int,audit_status:int,sku_count:int,spu_status:int,changed:bool}
     */
    private function doShelf(int $pid, int $isShow, string $reason, int $adminId, array $opts = []): array
    {
        $isBatch = !empty($opts['log_action']);
        $now = date('Y-m-d H:i:s');

        $tx = Db::transaction(function () use ($pid, $isShow, $now) {
            $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
            if (!$p) {
                throw new ValidateException('商品不存在');
            }
            $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
            $auditStatus = $ext ? (int)($ext['audit_status'] ?? 0) : self::AUDIT_NONE;
            $currentShow = (int)($p['is_show'] ?? 0);
            $stats = ProductPublishGuardService::skuStats($pid, $p);

            // 幂等：已处于目标状态 → 不写库/日志/通知
            if ($currentShow === $isShow) {
                return [
                    'product' => $p,
                    'ext' => $ext,
                    'audit_status' => $auditStatus,
                    'sku_count' => $stats['sku_count'],
                    'changed' => false,
                ];
            }

            if ($isShow === 1) {
                // 上架闸门：已通过审核 + 售价>0 + 主图 + ≥1 可见 SKU + 非议价档位价覆盖
                if ($auditStatus !== self::AUDIT_APPROVED) {
                    throw new ValidateException('商品未通过审核，不能上架；请先提交并通过审核');
                }
                ProductPublishGuardService::assertSaleable($pid, $p, ProductPublishGuardService::SCENE_SHELF);

                $affected = Db::name('store_product')
                    ->where('product_id', $pid)->where('is_del', 0)->where('is_show', 0)
                    ->update(['is_show' => 1, 'status' => 1, 'mer_status' => 1, 'is_used' => 1]);
                if ((int)$affected === 0) {
                    $fresh = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
                    if ($fresh && (int)$fresh['is_show'] === 1) {
                        return [
                            'product' => $fresh,
                            'ext' => $ext,
                            'audit_status' => $auditStatus,
                            'sku_count' => $stats['sku_count'],
                            'changed' => false,
                        ];
                    }
                    throw new ValidateException('商品状态已变化，请刷新后重试');
                }
            } else {
                // 下架不限制审核状态（含异常在售草稿 516/517）；不改 audit_status/audit_time
                $affected = Db::name('store_product')
                    ->where('product_id', $pid)->where('is_del', 0)->where('is_show', 1)
                    ->update(['is_show' => 0]);
                if ((int)$affected === 0) {
                    $fresh = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
                    if ($fresh && (int)$fresh['is_show'] === 0) {
                        return [
                            'product' => $fresh,
                            'ext' => $ext,
                            'audit_status' => $auditStatus,
                            'sku_count' => $stats['sku_count'],
                            'changed' => false,
                        ];
                    }
                    throw new ValidateException('商品状态已变化，请刷新后重试');
                }
            }

            // 显式写本地 update_time（避免 DB 默认 UTC 造成列表更新时间/排序偏移）；不改审核字段
            if ($ext) {
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(['update_time' => $now]);
            }

            return [
                'product' => $p,
                'ext' => $ext,
                'audit_status' => $auditStatus,
                'sku_count' => $stats['sku_count'],
                'changed' => true,
            ];
        });

        $changed = !empty($tx['changed']);
        $spuStatus = -1;

        if ($changed) {
            // 提交后副作用：SPU 同步 → 清缓存 → 日志 → 下架通知（失败只记日志、不回滚 DB）
            $this->syncSpu($pid);
            $this->clearProductCache($pid);
            $spuStatus = $this->spuStatus($pid);

            $action = $isBatch ? (string)$opts['log_action'] : ($isShow === 1 ? 'manage_shelf_on' : 'manage_shelf_off');
            $payload = [
                'is_show' => $isShow,
                'reason' => $isShow === 0 ? $reason : '',
                'changed' => true,
                'result' => 'changed',
                'spu_status' => $spuStatus,
                'source' => 'mer_admin',
            ];
            if ($isBatch) {
                $payload['batch_id'] = (string)($opts['batch_id'] ?? '');
                $payload['op'] = (string)($opts['op'] ?? '');
            }
            $this->logAction($adminId, $action, $pid, $payload);

            if ($isShow === 0) {
                $this->notifyOffline($tx['product'], $reason, $adminId, $now);
            }
        } else {
            $spuStatus = $this->spuStatus($pid);
            // 批量：未变更项也按契约记日志（单条幂等不写日志/不通知）
            if ($isBatch) {
                $this->logAction($adminId, (string)$opts['log_action'], $pid, [
                    'is_show' => $isShow,
                    'reason' => $isShow === 0 ? $reason : '',
                    'changed' => false,
                    'result' => 'unchanged',
                    'spu_status' => $spuStatus,
                    'batch_id' => (string)($opts['batch_id'] ?? ''),
                    'op' => (string)($opts['op'] ?? ''),
                    'source' => 'mer_admin',
                ]);
            }
        }

        return [
            'product_id' => $pid,
            'is_show' => $isShow,
            'audit_status' => (int)$tx['audit_status'],
            'sku_count' => (int)$tx['sku_count'],
            'spu_status' => (int)$spuStatus,
            'changed' => $changed,
        ];
    }

    /**
     * 上架/下架闸门只读预检（不写库/不写日志/不发通知；供自测、部署前 dry-run 与排障）。
     * 逻辑与 doShelf 前置校验一致；已处于目标状态返回 unchanged=true。
     * @return array{product_id:int,is_show:int,audit_status:int,sku_count:int,missing_tier:bool,changed:bool,ok:bool}
     */
    public function dryRunShelf(int $productId, int $isShow): array
    {
        $p = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $productId)->find() ?: [];
        $auditStatus = $ext ? (int)($ext['audit_status'] ?? 0) : self::AUDIT_NONE;
        $stats = ProductPublishGuardService::skuStats($productId, $p);
        $currentShow = (int)($p['is_show'] ?? 0);
        if ($currentShow === $isShow) {
            return [
                'product_id' => $productId, 'is_show' => $currentShow, 'audit_status' => $auditStatus,
                'sku_count' => $stats['sku_count'], 'missing_tier' => $stats['missing_tier'],
                'changed' => false, 'ok' => true,
            ];
        }
        if ($isShow === 1) {
            if ($auditStatus !== self::AUDIT_APPROVED) {
                throw new ValidateException('商品未通过审核，不能上架；请先提交并通过审核');
            }
            ProductPublishGuardService::assertSaleable($productId, $p, ProductPublishGuardService::SCENE_SHELF);
        }
        return [
            'product_id' => $productId, 'is_show' => $isShow, 'audit_status' => $auditStatus,
            'sku_count' => $stats['sku_count'], 'missing_tier' => $stats['missing_tier'],
            'changed' => true, 'ok' => true,
        ];
    }

    /**
     * 提交审核只读预检（不写库/不写日志/不发通知；供自测、部署前 dry-run 与排障）。
     * 逻辑与 submitOne 前置校验一致。
     * @return array{product_id:int,ok:bool,would_auto_approve:bool,audit_status:int}
     */
    public function dryRunSubmit(int $productId): array
    {
        $p = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $productId)->find() ?: [];
        $st = $ext ? (int)($ext['audit_status'] ?? 0) : self::AUDIT_DRAFT;
        $this->assertDraftStatus($st);
        ProductPublishGuardService::assertSubmittable($productId, $p, $ext);
        $auditRequired = ProductAuditConfig::required();
        return [
            'product_id' => $productId,
            'ok' => true,
            'would_auto_approve' => !$auditRequired,
            'audit_status' => $st,
        ];
    }

    // ==================================================================
    // 提交审核
    // ==================================================================

    /**
     * 草稿提交审核（单条/批量≤100；契约 §5.4.5 + lead 对齐：仅草稿可提交）。
     * @param array $raw     {ids: []}（兼容 product_id 单条）
     * @param int   $adminId
     * @return array{message:string,data:array}
     */
    public function submit(array $raw, int $adminId): array
    {
        $idsRaw = $raw['ids'] ?? ($raw['product_id'] ?? []);
        $ids = $this->normalizeIds($idsRaw);
        if (!$ids) {
            throw new ValidateException('请先勾选商品');
        }
        if (count($ids) > self::SUBMIT_LIMIT) {
            throw new ValidateException('单次最多提交 ' . self::SUBMIT_LIMIT . ' 条');
        }
        $auditRequired = ProductAuditConfig::required();

        $success = [];
        $failed = [];
        $messages = [];

        foreach ($ids as $id) {
            try {
                $res = $this->submitOne($id, $adminId, $auditRequired);
                $success[] = $id;
                $messages[(string)$id] = (string)$res['message'];
            } catch (\Throwable $e) {
                $failed[] = ['id' => $id, 'message' => $e->getMessage()];
            }
        }

        $this->logAction($adminId, 'manage_submit_batch', 0, [
            'total' => count($ids),
            'success' => count($success),
            'failed' => count($failed),
            'auto' => !$auditRequired,
            'audit_enabled' => $auditRequired,
            'source' => 'mer_admin',
        ]);

        $ok = count($success);
        if ($auditRequired) {
            $message = '已提交 ' . $ok . ' 条';
        } else {
            $message = '已自动通过并上架 ' . $ok . ' 条（当前免审核）';
        }

        return [
            'message' => $message,
            'data' => [
                'total' => count($ids),
                'success' => $success,
                'failed' => $failed,
                'messages' => $messages,
                'auto' => !$auditRequired,
                'audit_enabled' => $auditRequired,
            ],
        ];
    }

    /**
     * 单条提交审核核心：状态门槛 → 发布校验 → 事务落库 → SPU/缓存/日志/通知。
     * @return array{message:string}
     */
    private function submitOne(int $pid, int $adminId, bool $auditRequired): array
    {
        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $this->assertDraftStatus($ext ? (int)($ext['audit_status'] ?? 0) : 0);

        // 发布校验（与小程序 publish 同口径 + 红线；平台提交不启用存量合规白名单）
        ProductPublishGuardService::assertSubmittable($pid, $p, $ext);
        // 负毛利商品必须走平台人工审核（即使全局免审核开启，也不能自动通过上架）
        $negSubmit = ProductPublishGuardService::negativeProfitIssues($pid, $p);
        $negNegative = !empty($negSubmit['negative']);
        $needAudit = $auditRequired || $negNegative;

        $now = date('Y-m-d H:i:s');

        $tx = Db::transaction(function () use ($pid, $now, $needAudit) {
            // 事务内复核状态，避免与 P0 审核/其他操作并发
            $curExt = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
            $this->assertDraftStatus($curExt ? (int)($curExt['audit_status'] ?? 0) : 0);

            if ($needAudit) {
                Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->update(['is_show' => 0]);
                $this->upsertExt($pid, [
                    'audit_status' => self::AUDIT_PENDING,
                    'submit_time' => $now,
                    'reject_reason' => '',
                    'update_time' => $now,
                ]);
                return ['auto' => false, 'audit_status' => self::AUDIT_PENDING, 'is_show' => 0];
            }

            // 免审核：提交即自动通过并上架（与小程序 publish autoApprove 同口径）
            Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->update([
                'is_show' => 1, 'status' => 1, 'mer_status' => 1, 'is_used' => 1,
            ]);
            $this->upsertExt($pid, [
                'audit_status' => self::AUDIT_APPROVED,
                'audit_time' => $now,
                'submit_time' => $now,
                'reject_reason' => '',
                'update_time' => $now,
            ] + ProductAuditOperatorService::systemColumns());
            return ['auto' => true, 'audit_status' => self::AUDIT_APPROVED, 'is_show' => 1];
        });

        $this->syncSpu($pid);
        $this->clearProductCache($pid);

        $this->logAction($adminId, 'manage_submit', $pid, [
            'auto' => !empty($tx['auto']),
            'audit_enabled' => $auditRequired,
            'negative_profit' => $negNegative,
            'forced_audit' => $negNegative && !$auditRequired,
            'source' => 'mer_admin',
        ]);

        if (!empty($tx['auto'])) {
            $this->notifyApproved($p, $adminId, $now);
            return ['message' => '已上架（当前免审核）'];
        }
        $this->notifySubmitted($p, $adminId, $now);
        return ['message' => $negNegative ? '已提交审核（负毛利，需平台人工审核）' : '已提交审核'];
    }

    /** 提交状态门槛：仅草稿（audit_status=0 或无 ext）可提交；其余给出明确原因 */
    private function assertDraftStatus(int $st): void
    {
        if ($st === self::AUDIT_PENDING) {
            throw new ValidateException('商品已在审核中');
        }
        if ($st === self::AUDIT_APPROVED) {
            throw new ValidateException('商品已通过审核，无需提交；如需修改请编辑后处理');
        }
        if ($st === self::AUDIT_REJECTED) {
            throw new ValidateException('仅草稿可提交审核；已驳回请商户在小程序修改后重提');
        }
        if ($st !== self::AUDIT_DRAFT) {
            throw new ValidateException('仅草稿可提交审核');
        }
    }

    // ==================================================================
    // 导出
    // ==================================================================

    /**
     * 导出数据（与 lst 相同筛选；忽略 page/limit；按 sort 排序；最多 5000 行，超限 truncated=true）。
     * @return array{rows:array,total:int,exported:int,truncated:bool,filters:array}
     */
    public function exportData(array $raw): array
    {
        $filters = $this->parseFilters($raw);

        $candidates = $this->fetchEnriched($filters);
        $nonStatus = $this->applyNonStatusFilters($candidates, $filters);
        $statusRows = $this->filterByStatus($nonStatus, $filters['status']);
        $sorted = $this->sortRows($statusRows, $filters['sort']);

        $total = count($sorted);
        $rows = array_slice($sorted, 0, self::EXPORT_LIMIT);
        $truncated = $total > self::EXPORT_LIMIT;

        $filtersOut = $filters;
        unset($filtersOut['page'], $filtersOut['limit']);

        return [
            'rows' => $rows,
            'total' => $total,
            'exported' => count($rows),
            'truncated' => $truncated,
            'filters' => $filtersOut,
        ];
    }

    /** 导出矩阵（表头 + 数据行；供 xlsx 构建与自测核对） */
    public function buildExportMatrix(array $rows): array
    {
        $data = [];
        foreach ($rows as $row) {
            $data[] = $this->exportRow($row);
        }
        return ['head' => self::EXPORT_HEADERS, 'data' => $data];
    }

    /** 构建 xlsx 二进制（32 列；Sheet=平台商品） */
    public function buildExportXlsx(array $rows): string
    {
        @set_time_limit(180);
        $mem = (string)ini_get('memory_limit');
        if ($mem !== '-1') {
            @ini_set('memory_limit', '512M');
        }

        $matrix = $this->buildExportMatrix($rows);
        $head = $matrix['head'];
        $data = $matrix['data'];
        $colCount = count($head);
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCount);

        $sheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $ws = $sheet->getActiveSheet();
        $ws->setTitle('平台商品');

        // 表头
        foreach ($head as $ci => $title) {
            $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1) . '1';
            $ws->setCellValueExplicit($coord, (string)$title, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $ws->getStyle('A1:' . $lastCol . '1')->getFont()->setBold(true);
        $ws->getStyle('A1:' . $lastCol . '1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('F2F3F5');

        // 数据（字符串显式按文本写入，避免以 = + - @ 开头的值被当作公式）
        $rowNum = 2;
        foreach ($data as $values) {
            foreach ($values as $ci => $val) {
                $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1) . $rowNum;
                if (is_string($val)) {
                    $ws->setCellValueExplicit($coord, $val, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } elseif (is_int($val) || is_float($val)) {
                    $ws->setCellValue($coord, $val);
                } else {
                    $ws->setCellValueExplicit($coord, (string)$val, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }
            $rowNum++;
        }
        $lastRow = max(2, $rowNum - 1);

        // 金额两位小数、整数列格式
        $ws->getStyle('G2:J' . $lastRow)->getNumberFormat()->setFormatCode('0.00');
        $ws->getStyle('K2:L' . $lastRow)->getNumberFormat()->setFormatCode('0');
        $ws->getStyle('N2:N' . $lastRow)->getNumberFormat()->setFormatCode('0');
        $ws->getStyle('AA2:AA' . $lastRow)->getNumberFormat()->setFormatCode('0');

        // 列宽
        for ($c = 1; $c <= $colCount; $c++) {
            $ws->getColumnDimensionByColumn($c)->setWidth(12);
        }
        foreach (['A' => 8, 'B' => 36, 'D' => 24, 'E' => 12, 'F' => 12, 'P' => 16, 'Q' => 14, 'R' => 14,
                     'S' => 12, 'T' => 14, 'U' => 14, 'V' => 14, 'X' => 24, 'Y' => 20, 'Z' => 32, 'AE' => 28] as $col => $w) {
            $ws->getColumnDimension($col)->setWidth($w);
        }
        $ws->freezePane('A2');
        $ws->setAutoFilter('A1:' . $lastCol . '1');

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($sheet);
        ob_start();
        try {
            $writer->save('php://output');
            $bin = ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $e;
        }
        return (string)$bin;
    }

    /** 单行导出值（32 列，顺序同 EXPORT_HEADERS） */
    private function exportRow(array $r): array
    {
        $missingLabels = [];
        foreach ((array)$r['_missing_keys'] as $mk) {
            if (isset(self::MISSING_LABELS[$mk])) {
                $missingLabels[] = self::MISSING_LABELS[$mk];
            }
        }
        return [
            (int)$r['product_id'],
            (string)$r['store_name'],
            (int)$r['mer_id'],
            (string)$r['mer_name'],
            (string)$r['cate1_name'],
            (string)$r['cate_name'],
            round((float)$r['_price'], 2),
            round((float)$r['_cost'], 2),
            round((float)$r['_min_price'], 2),
            round((float)$r['_ot_price'], 2),
            (int)$r['stock'],
            (int)$r['once_min_count'],
            (string)$r['unit_name'],
            (int)$r['sku_count'],
            $this->spuStatusText((int)$r['spu_status']),
            (string)$r['bar_code'],
            (string)($r['box_spec'] ?? ''),
            (string)($r['net_content'] ?? ''),
            (string)($r['shelf_life'] ?? ''),
            (string)($r['storage_temp'] ?? ''),
            (string)($r['exec_standard'] ?? ''),
            (string)($r['origin'] ?? ''),
            ((int)($r['is_import'] ?? 0) === 1 ? '是' : '否'),
            (string)($r['producer'] ?? ''),
            (string)($r['license_no'] ?? ''),
            (string)($r['packaging_image'] ?? ''),
            ((int)($r['quality_score'] ?? 0) > 0 ? (int)$r['quality_score'] : '未评分'),
            $this->priceRiskText($r),
            (string)$r['audit_status_text'],
            (string)$r['shelf_text'],
            implode('、', $missingLabels),
            (string)$r['update_time'],
        ];
    }

    private function spuStatusText(int $status): string
    {
        if ($status === 1) {
            return '在售';
        }
        if ($status === 0) {
            return '非在售';
        }
        return '无SPU';
    }

    private function priceRiskText(array $r): string
    {
        $risk = (int)$r['price_risk'];
        if ($risk === 2) {
            return '低于红线价';
        }
        if ($risk === 1) {
            return ((float)$r['_cost'] <= 0) ? '无红线价' : '售价低于最低批发价';
        }
        return '正常';
    }

    /** 写导出日志（manage_export） */
    public function logExport(int $adminId, array $filters, int $rows, int $total, bool $truncated): void
    {
        $this->logAction($adminId, 'manage_export', 0, [
            'filters' => $filters,
            'rows' => $rows,
            'total' => $total,
            'truncated' => $truncated,
            'source' => 'mer_admin',
        ]);
    }

    // ==================================================================
    // 质量分重算
    // ==================================================================

    /**
     * 质量分重算（选中≤500 或全部≤500；契约 §5.4.7）。
     * @param array $raw     {ids?: [], all?: 0|1}
     * @param int   $adminId
     * @return array{message:string,data:array}
     */
    public function qualityRecalc(array $raw, int $adminId): array
    {
        $ids = $this->normalizeIds($raw['ids'] ?? []);
        $all = $this->intParam($raw, 'all') === 1;

        if (!$ids && !$all) {
            throw new ValidateException('请选择商品或全部重算');
        }
        if ($ids) {
            if (count($ids) > self::QUALITY_LIMIT) {
                throw new ValidateException('单次最多重算 ' . self::QUALITY_LIMIT . ' 件，请分批或先筛选');
            }
        } else {
            $allIds = Db::name('store_product')->where('is_del', 0)->order('product_id', 'asc')->column('product_id');
            if (count($allIds) > self::QUALITY_LIMIT) {
                throw new ValidateException('单次最多重算 ' . self::QUALITY_LIMIT . ' 件，请分批或先筛选');
            }
            $ids = $this->normalizeIds($allIds);
            if (!$ids) {
                throw new ValidateException('没有可重算的商品');
            }
        }

        /** @var QualityScoreService $quality */
        $quality = app()->make(QualityScoreService::class);
        $now = date('Y-m-d H:i:s');

        $scores = [];
        $failed = [];
        foreach ($ids as $id) {
            try {
                $p = Db::name('store_product')->where('product_id', $id)->where('is_del', 0)->find();
                if (!$p) {
                    $failed[] = ['id' => $id, 'message' => '商品不存在'];
                    continue;
                }
                $ext = Db::name('meishida_product_ext')->where('product_id', $id)->find();
                if (!$ext) {
                    $failed[] = ['id' => $id, 'message' => '商品缺少扩展记录（ext），质量分未保存'];
                    continue;
                }
                [$score] = $quality->recalc($id);
                // 显式写本地 update_time（QualityScoreService 只写 quality_score，DB 默认会写成 UTC）
                try {
                    Db::name('meishida_product_ext')->where('product_id', $id)->update(['update_time' => $now]);
                } catch (\Throwable $e) {
                }
                $scores[] = (int)$score;
            } catch (\Throwable $e) {
                $failed[] = ['id' => $id, 'message' => mb_substr($e->getMessage(), 0, 120)];
            }
        }

        $count = count($scores);
        $avg = $count > 0 ? round(array_sum($scores) / $count, 1) : 0;
        $below60 = 0;
        foreach ($scores as $s) {
            if ($s < 60) {
                $below60++;
            }
        }

        $this->logAction($adminId, 'manage_quality_recalc', 0, [
            'all' => $all,
            'requested' => count($ids),
            'count' => $count,
            'avg' => $avg,
            'below60' => $below60,
            'failed' => $failed,
            'source' => 'mer_admin',
        ]);

        return [
            'message' => '已重算 ' . $count . ' 件',
            'data' => [
                'count' => $count,
                'avg' => $avg,
                'below60' => $below60,
                'failed' => $failed,
            ],
        ];
    }

    // ==================================================================
    // 副作用/公共能力（P1b 可复用）
    // ==================================================================

    /** 写管理日志（失败不影响业务） */
    public function logAction(int $adminId, string $action, int $productId, array $payload): void
    {
        try {
            if (!isset($payload['source'])) {
                $payload['source'] = 'mer_admin';
            }
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                $json = '{}';
            }
            Db::name('meishida_sima_log')->insert([
                'uid' => $adminId,
                'role' => 'admin',
                'action' => $action,
                'product_id' => $productId,
                'payload' => $json,
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('meishida product manage log fail action=' . $action . ' pid=' . $productId . ': ' . $e->getMessage());
        }
    }

    /** 同步 SPU 状态（按商品当前 is_show/status/mer_status/is_used 派生；失败只记日志） */
    public function syncSpu(int $productId): void
    {
        try {
            app()->make(SpuRepository::class)->changeStatus($productId, 0);
        } catch (\Throwable $e) {
            Log::error('meishida product manage spu sync fail pid=' . $productId . ': ' . $e->getMessage());
        }
    }

    /** 清商品缓存（与 P0 一致；失败只记日志） */
    public function clearProductCache(int $productId): void
    {
        try {
            Cache::tag('get_product')->clear();
            cache('_get_content_' . $productId, null);
        } catch (\Throwable $e) {
            Log::warning('meishida product manage cache clear fail pid=' . $productId . ': ' . $e->getMessage());
        }
    }

    /** 读取商品 SPU 状态：1 在售 / 0 非在售 / -1 无 SPU */
    public function spuStatus(int $productId): int
    {
        return (int)($this->spuInfo($productId)['status'] ?? self::AUDIT_NONE);
    }

    /** SPU 明细：{exists, status} */
    public function spuInfo(int $productId): array
    {
        $rows = Db::name('store_spu')->where('product_id', $productId)
            ->where('product_type', 0)->where('activity_id', 0)
            ->field('status')->select()->toArray();
        if (!$rows) {
            return ['exists' => false, 'status' => self::AUDIT_NONE];
        }
        $status = 0;
        foreach ($rows as $r) {
            if ((int)($r['status'] ?? 0) === 1) {
                $status = 1;
                break;
            }
        }
        return ['exists' => true, 'status' => $status];
    }

    /** ext upsert（提交审核用；缺 ext 的草稿补建一行） */
    public function upsertExt(int $productId, array $data): void
    {
        $exists = Db::name('meishida_product_ext')->where('product_id', $productId)->find();
        if ($exists) {
            Db::name('meishida_product_ext')->where('product_id', $productId)->update($data);
        } else {
            Db::name('meishida_product_ext')->insert(array_merge(['product_id' => $productId], $data));
        }
    }

    /**
     * 下架通知：v2 事件 product.offline；未接管（当前 msd_notify_v2_enabled=0）→ 旧链站内信兜底（每个商户管理员一条）。
     * @return bool v2 是否接管
     */
    public function notifyOffline(array $product, string $reason, int $adminId, string $now): bool
    {
        $pid = (int)($product['product_id'] ?? 0);
        $merId = (int)($product['mer_id'] ?? 0);
        $name = (string)($product['store_name'] ?? '');
        $handled = false;
        try {
            $handled = NoticeDispatchService::fire('product.offline', [
                'product_id' => $pid,
                'mer_id' => $merId,
                'product_name' => $name,
                'reason' => $reason,
                'op_time' => $now,
                'actor_admin_id' => $adminId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('notify v2 product.offline fail pid=' . $pid . ': ' . $e->getMessage());
        }
        if (!$handled) {
            try {
                $uids = Db::name('meishida_merchant_staff')
                    ->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)->column('uid');
                if ($uids) {
                    /** @var MerchantNoticeRepository $notice */
                    $notice = app()->make(MerchantNoticeRepository::class);
                    $title = '商品已被平台下架';
                    $content = '《' . $name . '》已被平台下架：' . $reason . '。如有疑问请联系平台运营。';
                    $link = '/pages/meishida-merchant/merchant-products';
                    foreach ($uids as $uid) {
                        $notice->push((int)$uid, $merId, 'product', $title, $content, $link);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('meishida product manage offline notice fail pid=' . $pid . ': ' . $e->getMessage());
            }
        }
        return $handled;
    }

    /**
     * 审核通过通知（免审核自动通过时调用）：v2 product.approved；旧链兜底同小程序 autoApprove。
     * @return bool v2 是否接管
     */
    public function notifyApproved(array $product, int $adminId, string $now): bool
    {
        $pid = (int)($product['product_id'] ?? 0);
        $merId = (int)($product['mer_id'] ?? 0);
        $name = (string)($product['store_name'] ?? '');
        $handled = false;
        try {
            $handled = NoticeDispatchService::fire('product.approved', [
                'product_id' => $pid,
                'mer_id' => $merId,
                'product_name' => $name,
                'reason' => '',
                'result' => '已通过并上架（当前免审核）',
                'audit_time' => $now,
                'actor_admin_id' => $adminId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('notify v2 product.approved fail pid=' . $pid . ': ' . $e->getMessage());
        }
        if (!$handled) {
            try {
                $uids = Db::name('meishida_merchant_staff')
                    ->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)->column('uid');
                if ($uids) {
                    /** @var MerchantNoticeRepository $notice */
                    $notice = app()->make(MerchantNoticeRepository::class);
                    foreach ($uids as $uid) {
                        $notice->push(
                            (int)$uid,
                            $merId,
                            'product',
                            '商品审核通过',
                            '《' . $name . '》已通过平台审核并上架，可正常展示与交易。',
                            '/pages/meishida-merchant/merchant-product-edit?id=' . $pid
                        );
                    }
                }
            } catch (\Throwable $e) {
                Log::error('meishida product manage approved notice fail pid=' . $pid . ': ' . $e->getMessage());
            }
        }
        return $handled;
    }

    /** 提交审核通知（v2 product.submitted；当前 v2 关→静默，与小程序 publish 一致） */
    public function notifySubmitted(array $product, int $adminId, string $now): bool
    {
        $pid = (int)($product['product_id'] ?? 0);
        $merId = (int)($product['mer_id'] ?? 0);
        try {
            return NoticeDispatchService::fire('product.submitted', [
                'product_id' => $pid,
                'mer_id' => $merId,
                'product_name' => (string)($product['store_name'] ?? ''),
                'submit_time' => $now,
                'actor_admin_id' => $adminId,
                'allow_self' => false,
            ]);
        } catch (\Throwable $e) {
            Log::warning('notify v2 product.submitted fail pid=' . $pid . ': ' . $e->getMessage());
            return false;
        }
    }

    // ==================================================================
    // 参数/工具
    // ==================================================================

    private function strParam(array $raw, string $key, string $default = ''): string
    {
        $v = $raw[$key] ?? $default;
        return is_scalar($v) ? (string)$v : $default;
    }

    private function intParam(array $raw, string $key, int $default = 0): int
    {
        $v = $raw[$key] ?? $default;
        return is_scalar($v) ? (int)$v : $default;
    }

    /** 下架原因：trim；≤200 字；空则默认「平台运营下架」 */
    private function normalizeOfflineReason($raw): string
    {
        $reason = is_scalar($raw) ? trim((string)$raw) : '';
        if (mb_strlen($reason) > 200) {
            throw new ValidateException('下架原因不能超过 200 字');
        }
        return $reason !== '' ? $reason : self::DEFAULT_OFFLINE_REASON;
    }

    /** 删除原因：trim；≤200 字；空则默认「平台删除」 */
    private function normalizeDeleteReason($raw): string
    {
        $reason = is_scalar($raw) ? trim((string)$raw) : '';
        if (mb_strlen($reason) > 200) {
            throw new ValidateException('删除原因不能超过 200 字');
        }
        return $reason !== '' ? $reason : '平台删除';
    }

    /** ids 归一：数组/逗号串/单值 → 去重正整数列表（保序） */
    private function normalizeIds($raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            $raw = [$raw];
        }
        $ids = [];
        foreach ($raw as $v) {
            if (!is_scalar($v)) {
                continue;
            }
            $id = (int)$v;
            if ($id > 0 && !isset($ids[$id])) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }
}
