<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户商品编辑保存（W1）
// +----------------------------------------------------------------------
// | 范围：只改「本店商品」的基础资料 + 合规资料 + 简单 SKU 价格/库存/成本；
// |       不做 SKU 增删、不做规格结构变更（那是旧 /mer 的完整编辑链路，W2 再接）。
// | 越权：mer_id 只来自 token 上下文；product.mer_id 与 token 不一致 → 403 TENANT_MISMATCH。
// | 审核：改动「资料字段」后按平台审核开关处理（2026-12-19 M1 双轨口径）：
// |   · 需审核 + 商品在售（is_show=1 且 audit_status=3）：新值进 ext.pending_payload「待审区」，
// |     主表保持旧值 → 买家继续看到旧信息、商品不下架（不动 is_show / status / spu.status）；
// |   · 需审核 + 商品非在售（草稿/驳回/已下架）：沿用旧行为，写主表 + 下架转待审；
// |   · 免审核：自动通过（audit_status=3）保持可售；
// |   · 交易字段（price/cost/stock/skus）不算资料变更：即时生效、不重审、不下架。
// |   响应里的 audit 块单独返回「是否需要审核 / 是否已提交 / 当前审核状态 / 下一步动作」。
// | 事务：商品 + 合规扩展 + SKU + 业务日志 + 统一审计同一事务；审计失败 → 回滚。
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\service\meishida\SpuSyncService;
use app\common\services\meishida\ProductAuditConfig;
use app\common\services\meishida\ProductAuditOperatorService;
use app\common\services\meishida\ProductMaterialPendingService;
use app\common\services\meishida\SkuNameService;
use app\common\services\meishida\SkuUnitService;
use think\facade\Db;
use think\facade\Log;
use think\exception\ValidateException;

class V6MerchantProductWriteService
{
    const AUDIT_DRAFT = 0;
    const AUDIT_PENDING = 1;
    const AUDIT_REJECTED = 2;
    const AUDIT_APPROVED = 3;

    /** 商品详情文本上限（与 MerchantProductRepository::CONTENT_MAX 同值） */
    const CONTENT_MAX = 2000;

    const AUDIT_STATUS_TEXT = [
        self::AUDIT_DRAFT => '草稿',
        self::AUDIT_PENDING => '待审核',
        self::AUDIT_REJECTED => '已驳回',
        self::AUDIT_APPROVED => '已通过',
    ];

    /** 商品主表可编辑字段 => 最长长度 / 校验类型 */
    const PRODUCT_FIELDS = [
        'store_name' => ['max' => 128, 'type' => 'str', 'material' => true],
        'store_info' => ['max' => 256, 'type' => 'str', 'material' => true],
        // 2026-12-23 老板口径：售卖单位属经营信息，改它不重审（material=false）。
        // 注意 materialChanged 另有一条显式跳过（$f === 'unit_name'），两处都写是为了「改口径只改一处」时不被漏掉。
        'unit_name' => ['max' => 16, 'type' => 'str', 'material' => false],
        'cate_id' => ['type' => 'cate', 'material' => true],
        // 2026-12-20 13:35 老板口径：**主图 / 图集免平台审核，保存即生效**。
        // material=false + instant=true：不参与「资料变更」复审判定、不进 ext.pending_payload 待审区，
        // 与 price/stock 一样在主表直接落库（SPU 由事务内 safeSync 回刷，C 端立即可见）。
        'image' => ['max' => 256, 'type' => 'image', 'material' => false, 'instant' => true],
        'slider_image' => ['max' => 2000, 'type' => 'images', 'material' => false, 'instant' => true],
        // 交易字段：即时生效、不重审、不下架（与 /m6/api/product/update/:id 的 patchPriceStock 同口径）
        'price' => ['type' => 'price', 'material' => false],
        'cost' => ['type' => 'cost', 'material' => false],
        'stock' => ['type' => 'stock', 'material' => false],
        'is_price_negotiable' => ['type' => 'bool', 'material' => true],
        'price_negotiable_text' => ['max' => 255, 'type' => 'str', 'material' => true],
        'bar_code' => ['max' => 15, 'type' => 'str', 'material' => true],
        // 2026-12-19 白名单放开（低风险、商品级资料字段）：
        //  · keyword      → eb_store_product.keyword varchar(128)：搜索关键词，纯展示/检索用
        //  · delivery_way → eb_store_product.delivery_way varchar(100)：1=自提 2=快递 3=同城
        // 二者都只影响「商品后续如何售卖/被搜到」，不改动已下单订单、不动规格结构；
        // 按「资料类」处理 → 需审核时同样转待审（与小程序 contentChanged() 口径一致）。
        'keyword' => ['max' => 128, 'type' => 'str', 'material' => true],
        'delivery_way' => ['type' => 'delivery', 'material' => true],
        'sort' => ['type' => 'int', 'material' => false],
    ];

    /** 合规扩展可编辑字段（eb_meishida_product_ext） */
    const EXT_FIELDS = [
        'variety' => 64,
        'brand_name' => 64,
        'standard_no' => 64,
        'shelf_life' => 64,
        'storage_temp' => 64,
        'exec_standard' => 64,
        'glaze_rate' => 32,
        'box_spec' => 64,
        'net_content' => 64,
        'origin' => 64,
        'producer' => 128,
        'license_no' => 64,
        'packaging_image' => 500,
        'import_docs' => 500,
        'custom_specs' => 500,
    ];

    // ==================================================================
    // 保存
    // ==================================================================

    /**
     * @param array $params 原始请求参数
     * @param array $ctx    V6MerchantContextService::resolve() 结果（含 mer_id/admin/role_name/is_owner）
     * @param int   $merId  token 上下文 mer_id（唯一可信来源）
     * @return array
     */
    public function save(array $params, array $ctx, int $merId): array
    {
        // 2026-12-20 配送方式（老板 1+2+3）：/save 通道同时接受 `delivery_way` 与 `delivery_ways`
        // （商户端发布页的表单字段叫 delivery_ways（数组），主表列叫 delivery_way（逗号串））。
        // 统一在入口收敛成主表列名，后续「白名单校验 / 待审区 / apply()」全部只认 delivery_way，
        // 避免两套键名各自落库/各自 pending → 审核通过只生效一半。
        if (!array_key_exists('delivery_way', $params) && array_key_exists('delivery_ways', $params)) {
            // 2026-12-20 热修：数组必须在此收敛为 '1,3' 形式（主表列格式），
            // 否则下游 (string) 强转会报 Array to string conversion 并让 /save 500。
            $params['delivery_way'] = is_array($params['delivery_ways'])
                ? implode(',', array_values(array_unique(array_map('intval', $params['delivery_ways']))))
                : $params['delivery_ways'];
        }
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::merchantOperator($ctx);
        $adminId = (int)($ctx['admin']['merchant_admin_id'] ?? 0);
        $pid = (int)($params['product_id'] ?? 0);
        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }

        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $pid]);
        }
        // 越权红线：只允许改自己店铺商品
        if ((int)$p['mer_id'] !== $merId) {
            throw new V6WriteException(403, 'TENANT_MISMATCH', '无权修改其它品牌的商品', ['missing' => 'mer.scope']);
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $auditStatus = (int)($ext['audit_status'] ?? self::AUDIT_DRAFT);

        // ---------- 1) 参数白名单 + 校验 ----------
        $productUpdate = [];
        $extUpdate = [];
        $skuUpdates = [];
        $before = [];
        $changedFields = [];
        $errors = [];

        foreach (self::PRODUCT_FIELDS as $field => $rule) {
            if (!array_key_exists($field, $params)) {
                continue;
            }
            $raw = $params[$field];
            try {
                $val = $this->validateField($field, $rule, $raw);
            } catch (ValidateException $e) {
                $errors[$field] = $e->getMessage();
                continue;
            }
            $productUpdate[$field] = $val;
            $before[$field] = $this->normalizeValue($field, $p[$field] ?? null);
            if (!$this->sameValue($before[$field], $val)) {
                $changedFields[] = $field;
            }
        }
        foreach (self::EXT_FIELDS as $field => $max) {
            if (!array_key_exists($field, $params)) {
                continue;
            }
            $val = $this->strOrEmpty($params[$field], $max);
            // 2026-12-24 老板口径：包装规格必填。本次显式提交该键时不允许空/纯空白（未提交 = 不改，不查存量）。
            if ($field === 'box_spec' && $val === '') {
                $errors['box_spec'] = '包装规格不能为空';
                continue;
            }
            $extUpdate[$field] = $val;
            $before[$field] = (string)($ext[$field] ?? '');
            if ((string)$before[$field] !== (string)$val) {
                $changedFields[] = $field;
            }
        }
        if (array_key_exists('is_import', $params)) {
            $val = (int)((string)$params['is_import'] === '1' || $params['is_import'] === 1 || $params['is_import'] === true) ? 1 : 0;
            $extUpdate['is_import'] = $val;
            $before['is_import'] = (int)($ext['is_import'] ?? 0);
            if ($before['is_import'] !== $val) {
                $changedFields[] = 'is_import';
            }
        }

        // ---------- 1b) 商品文案 5 段（详情 + 产品优势/适合门店/推荐做法） ----------
        // 这 4 段都不在 eb_store_product 表：详情落 eb_store_product_content（type=0 段落 HTML），
        // 3 个参数落 eb_meishida_product_ext 三列。因此不进 PRODUCT_FIELDS 的通用循环，单独取值/落库；
        // 转义与长度规则一律复用 MerchantProductRepository（与小程序同源，避免两端漂移）。
        // 空值语义与小程序一致：未提交该键 = 保留库里原值；提交空串 = 显式清空。
        $copyContent = null;
        if (array_key_exists('content_text', $params)) {
            $text = str_replace(["\r\n", "\r"], "\n", (string)$params['content_text']);
            $lines = [];
            foreach (explode("\n", $text) as $line) {
                $line = trim($line);
                if ($line !== '') $lines[] = $line;
            }
            $copyContent = implode("\n", $lines);
            if (mb_strlen($copyContent) > self::CONTENT_MAX) {
                $errors['content_text'] = '商品详情不能超过 ' . self::CONTENT_MAX . ' 个字';
                $copyContent = null;
            } else {
                $before['content_text'] = $this->contentTextOfProduct($pid);
                if (!$this->sameValue($before['content_text'], $copyContent)) {
                    $changedFields[] = 'content_text';
                }
            }
        }
        if (array_key_exists('product_params', $params)) {
            $pp = $params['product_params'];
            if (is_string($pp)) $pp = json_decode($pp, true);
            if (!is_array($pp)) $pp = [];
            $ppLabels = ['advantage' => '产品优势', 'fit_store' => '适合门店', 'recommend' => '推荐做法'];
            $ppCols = ['advantage' => 'product_advantage', 'fit_store' => 'fit_store', 'recommend' => 'recommend_way'];
            $ppChanged = false;
            foreach ($ppLabels as $k => $label) {
                if (!array_key_exists($k, $pp)) continue;
                $v = trim((string)$pp[$k]);
                if (mb_strlen($v) > 200) {
                    $errors['product_params.' . $k] = $label . '不能超过 200 个字';
                    continue;
                }
                $col = $ppCols[$k];
                $before['product_params.' . $k] = (string)($ext[$col] ?? '');
                if ($before['product_params.' . $k] !== $v) {
                    $extUpdate[$col] = $v;
                    $ppChanged = true;
                }
            }
            if ($ppChanged) $changedFields[] = 'product_params';
        }

        // SKU：本通道（/m6/api/product/save，商户端「保存资料」）只落已有 value_id 的价格/成本/库存（不增删规格）。
        // 2026-12-30 修：规格名（sku）/ 规格描述（detail）/ 售卖单位（unit）/ 包装规格（box_spec）不归本通道落库，
        //   若显式带了与库里不同的值 → 直接 400 拒绝并指路「保存改价与库存」（/m6/api/product/update/:id 规格表），
        //   不能再「校验通过但静默丢弃」——商户端曾同时改名称+规格后点「保存资料」，规格改动被静默还原。
        if (isset($params['skus']) && is_array($params['skus'])) {
            $skuRows = Db::name('store_product_attr_value')->where('product_id', $pid)
                ->field('value_id,unique,sku,detail,unit,box_spec,price,cost,stock')->select()->toArray();
            $skuMap = [];
            foreach ($skuRows as $s) {
                $skuMap[(int)$s['value_id']] = $s;
            }
            foreach (array_values($params['skus']) as $idx => $item) {
                if (!is_array($item)) continue;
                $vid = (int)($item['value_id'] ?? 0);
                if ($vid <= 0 || !isset($skuMap[$vid])) {
                    $errors['skus'] = '规格不存在或不属于该商品';
                    continue;
                }
                $lineLabel = SkuNameService::rowLabel((int)$idx);
                $guide = '请点「保存改价与库存」提交规格表修改（保存资料不改规格）';
                // 规格名（sku）：带了不同值 → 拒绝（相同值视为整行回传，忽略不报错）
                if (array_key_exists('sku', $item)) {
                    $inSkuName = SkuNameService::clean($item['sku']);
                    if ($inSkuName !== SkuNameService::clean($skuMap[$vid]['sku'] ?? '')) {
                        $errors['skus.' . $vid . '.sku'] = $lineLabel . '产品规格不能用「保存资料」修改，' . $guide;
                    }
                }
                // 规格描述（detail）：本通道不改，带的组合与库里不同 → 拒绝
                if (array_key_exists('detail', $item)) {
                    $inCombo = SkuNameService::comboKey($item['detail']);
                    $dbCombo = SkuNameService::comboKey($skuMap[$vid]['detail'] ?? '');
                    if ($inCombo !== '' && $inCombo !== $dbCombo) {
                        $errors['skus.' . $vid . '.detail'] = $lineLabel . '规格结构不能用「保存资料」修改，' . $guide;
                    }
                }
                // 售卖单位：空值按必填拦截；非空但与库里不同 → 拒绝
                if (array_key_exists('unit', $item)) {
                    $inUnit = SkuUnitService::clean($item['unit'], SkuUnitService::UNIT_MAX);
                    if ($inUnit === '') {
                        $errors['skus.' . $vid . '.unit'] = $lineLabel . '售卖单位不能为空';
                    } elseif ($inUnit !== SkuUnitService::clean($skuMap[$vid]['unit'] ?? '', SkuUnitService::UNIT_MAX)) {
                        $errors['skus.' . $vid . '.unit'] = $lineLabel . '售卖单位不能用「保存资料」修改，' . $guide;
                    }
                }
                // 包装规格：空值按必填拦截；非空但与库里不同 → 拒绝
                if (array_key_exists('box_spec', $item)) {
                    $inBox = SkuUnitService::clean($item['box_spec'], SkuUnitService::BOX_SPEC_MAX);
                    if ($inBox === '') {
                        $errors['skus.' . $vid . '.box_spec'] = $lineLabel . '包装规格不能为空';
                    } elseif ($inBox !== SkuUnitService::clean($skuMap[$vid]['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX)) {
                        $errors['skus.' . $vid . '.box_spec'] = $lineLabel . '包装规格不能用「保存资料」修改，' . $guide;
                    }
                }
                $patch = [];
                foreach (['price' => 'price', 'cost' => 'cost', 'stock' => 'stock'] as $k => $rule) {
                    if (!array_key_exists($k, $item)) continue;
                    try {
                        $patch[$k] = $this->validateField($k, ['type' => $rule], $item[$k]);
                    } catch (ValidateException $e) {
                        $errors['skus.' . $vid . '.' . $k] = $e->getMessage();
                    }
                }
                if (!$patch) continue;
                $skuUpdates[$vid] = $patch;
                $before['sku_' . $vid] = [
                    'price' => (float)$skuMap[$vid]['price'],
                    'cost' => (float)$skuMap[$vid]['cost'],
                    'stock' => (int)$skuMap[$vid]['stock'],
                ];
                $changedFields[] = 'sku:' . $vid;
            }
        }

        if ($errors) {
            throw new V6WriteException(400, 'PARAM_INVALID', '参数校验未通过：' . implode('；', array_values($errors)), [
                'errors' => $errors,
            ]);
        }
        if (!$productUpdate && !$extUpdate && !$skuUpdates && $copyContent === null) {
            throw new V6WriteException(400, 'PARAM_INVALID', '没有可保存的字段', ['field' => 'body']);
        }

        // ---------- 2) 审核策略 ----------
        $auditRequired = ProductAuditConfig::required();
        // 2026-12-20 P0「供货价修改需平台审核」：供货价是分润/毛利基数（ProfitCalcRepository::skuCosts()
        // 实时读 store_product.cost + store_product_attr_value.cost），在售商品改供货价一律进待审区，
        // 主表/SKU 保持旧值 → 审核期间分润按旧值算；通过后由 ProductMaterialPendingService::apply() 换新。
        $skuCostPending = [];
        $skuCostVids = [];
        $productCostPending = null;
        $costChanged = false;
        if (in_array('cost', $changedFields, true) && array_key_exists('cost', $productUpdate)) {
            $productCostPending = (float)$productUpdate['cost'];
            $costChanged = true;
        }
        foreach ($skuUpdates as $vid => $patch) {
            if (!array_key_exists('cost', $patch)) continue;
            $oldSkuCost = (float)($before['sku_' . $vid]['cost'] ?? 0);
            if (abs((float)$patch['cost'] - $oldSkuCost) < 0.0001) {
                // 值没变（前端整行回传）→ 不算修改，也不写库
                unset($skuUpdates[$vid]['cost']);
                if (!$skuUpdates[$vid]) unset($skuUpdates[$vid]);
                continue;
            }
            $skuRow = Db::name('store_product_attr_value')->where('value_id', $vid)->field('sku,unique')->find() ?: [];
            // 待审区按 SKU 展示串对齐（'' = 单规格），与审核闸门 costOverride / apply() 同 key
            $skuCostPending[(string)($skuRow['sku'] ?? '')] = (float)$patch['cost'];
            $skuCostVids[] = $vid;
            $costChanged = true;
        }
        if ($costChanged) {
            // 供货价必填且 >0（分润基数不能是 0）
            foreach (array_merge([$productCostPending ?? 0], array_values($skuCostPending)) as $c) {
                if ((float)$c <= 0) {
                    throw new V6WriteException(400, 'PARAM_INVALID', '请填写供货价（必须大于 0 元）', ['field' => 'cost']);
                }
            }
            // 商品级供货价必须落到 SKU（分润真源是 eb_store_product_attr_value.cost）：
            //  · 只有 1 个可见规格 → 同步写该 SKU
            //  · 多规格 → 拒绝含糊提交，要求按规格分别提交（避免主表与 SKU 不一致、分润读旧值）
            if ($productCostPending !== null) {
                $visibleSkus = Db::name('store_product_attr_value')->where('product_id', $pid)
                    ->where('is_show', 1)->field('sku,cost')->select()->toArray();
                if (count($visibleSkus) === 1) {
                    $skuCostPending[(string)$visibleSkus[0]['sku']] = $productCostPending;
                } elseif (count($visibleSkus) > 1) {
                    throw new V6WriteException(400, 'SKU_REQUIRED',
                        '多规格商品请按规格分别提交供货价（skus[]）', ['field' => 'skus']);
                }
            }
        }
        $materialChanged = false;
        foreach ($changedFields as $f) {
            if (strpos($f, 'sku:') === 0) {
                // SKU 价/成本/库存 = 交易字段，不算资料变更
                continue;
            }
            // 2026-12-23 老板口径：包装规格（箱规 box_spec）与售卖单位（unit_name）是经营信息，
            // 改了不下架重审（与小程序链 MerchantProductRepository::contentChanged() 同口径）。
            if ($f === 'box_spec' || $f === 'unit_name') {
                continue;
            }
            if (isset(self::PRODUCT_FIELDS[$f]) && !empty(self::PRODUCT_FIELDS[$f]['material'])) {
                $materialChanged = true;
                break;
            }
            if (isset(self::EXT_FIELDS[$f]) || $f === 'is_import') {
                $materialChanged = true;
                break;
            }
            // 2026-12-19 商品文案 5 段：详情与 3 个参数都属「资料」，改了就要重审（与小程序同口径）
            if ($f === 'content_text' || $f === 'product_params') {
                $materialChanged = true;
                break;
            }
        }

        // ---------- 2b) 即时生效字段（主图 / 图集，2026-12-20 13:35 免审口径） ----------
        // 这两个字段不在「资料变更」里，留在 $productUpdate 中随主表直接更新；
        // 这里只做一份回执/日志用的清单，前端据此说「主图已更新」而不是「已提交审核」。
        $instantFields = [];
        foreach ($changedFields as $f) {
            if (ProductMaterialPendingService::isImmediateField($f)) {
                $instantFields[] = $f;
            }
        }
        $instantLabels = array_map(
            static fn($f) => ProductMaterialPendingService::immediateLabel($f),
            $instantFields
        );

        $audit = [
            'required' => $auditRequired ? 1 : 0,
            'submitted' => 0,
            'auto_approved' => 0,
            'audit_status' => $auditStatus,
            'audit_status_text' => self::AUDIT_STATUS_TEXT[$auditStatus] ?? '',
            'next_action' => 'none',
            'message' => '',
            // 2026-12-20 13:35：图片类即时生效回执（前端 toast 用；空数组 = 本次没改图）
            'instant_fields' => $instantFields,
            'instant_labels' => $instantLabels,
            'instant_applied' => $instantFields ? 1 : 0,
        ];
        $now = V6WriteSupport::now();
        $productStatusPatch = [];
        $extPatch = [];
        /** 待审区：只放「供货价」（资料变更由商户自行修改，保存即生效） */
        $pendingMaterial = [];
        $pendingSupported = ProductMaterialPendingService::supported();
        // 是否已有「对外生效版本」（已通过 / 在售 / 仅供货价待审中的商品）：
        //   有生效版本 → 改资料直接保存生效、不进平台复核；草稿 / 已驳回 / 首次待审仍按首次发布审核流程。
        $pendingNow = ProductMaterialPendingService::load($pid);
        $pendingOnlyCost = !empty($pendingNow)
            && !array_diff(array_keys($pendingNow), [ProductMaterialPendingService::COST_KEY, ProductMaterialPendingService::SKU_COST_KEY]);
        $hasEffectiveVersion = $auditStatus === self::AUDIT_APPROVED
            || (int)($p['is_show'] ?? 0) === 1
            || $pendingOnlyCost;
        $useMaterialPending = false;
        // 只要已有对外生效版本（已通过 / 在售 / 供货价待审中）→ 改供货价仍进待审区，避免「待审期间再改一次」绕过审核；
        // 草稿/首次待审且未上架 → 直写（随首次提交审核一起审）。
        $costReviewRequired = $hasEffectiveVersion;
        $useCostPending = $costChanged && $auditRequired && $costReviewRequired && $pendingSupported;
        $costPendingReason = '';
        if ($costChanged && !$useCostPending) {
            $costPendingReason = !$auditRequired
                ? 'audit_disabled'
                : (!$pendingSupported ? 'pending_not_supported' : 'no_effective_version');
        }
        if ($costChanged) {
            // G5：改供货价需要「改价」权限（product.price.edit；店主恒定可）
            if (empty($ctx['is_owner']) && (int)($ctx['admin']['level'] ?? -1) !== 0) {
                $perm = app()->make(\app\common\services\v6\V6MerchantContextService::class);
                if (!$perm->can($ctx, 'product.price.edit')) {
                    throw new V6WriteException(403, 'COST_PERM_DENIED',
                        '没有改价权限（需要权限码 product.price.edit），不能修改供货价',
                        ['missing' => 'product.price.edit']);
                }
            }
        }
        $usePending = $useCostPending;

        // 只有真的走「供货价审核」时才把 cost 从即时写库集合里摘掉；免审核/已下架仍即时生效（旧行为）
        if ($useCostPending) {
            if (array_key_exists('cost', $productUpdate)) unset($productUpdate['cost']);
            foreach (($skuCostVids ?? []) as $vid) {
                unset($skuUpdates[$vid]['cost']);
                if (!$skuUpdates[$vid]) unset($skuUpdates[$vid]);
            }
        }

        if ($useCostPending) {
            // 供货价（商品级 + SKU 级）进待审区；上面已把这些值从 $productUpdate/$skuUpdates 摘掉。
            // 资料字段不再进待审区 —— 商户改资料直接写主库生效。
            $pendingMaterial = ProductMaterialPendingService::normalizeCostPayload($productCostPending, $skuCostPending);
            if (!$pendingMaterial) {
                throw new V6WriteException(400, 'PARAM_INVALID', '没有可保存的供货价', ['field' => 'body']);
            }
            $extPatch['audit_status'] = self::AUDIT_PENDING;
            $extPatch['submit_time'] = $now;
            $extPatch['reject_reason'] = '';
            $audit['submitted'] = 1;
            $audit['audit_status'] = self::AUDIT_PENDING;
            $audit['audit_status_text'] = '待审核';
            $audit['next_action'] = 'wait_audit';
            $audit['pending_material'] = array_keys($pendingMaterial);
            $audit['kept_online'] = 1;
            $audit['message'] = ($materialChanged || $copyContent !== null)
                ? '资料已保存并生效；供货价已提交平台审核，审核期间仍按原供货价结算，商品不会下架'
                : '供货价已提交平台审核；审核期间仍按原供货价结算，商品不会下架';
            if ($instantFields) {
                $audit['message'] .= '；' . implode('、', $instantLabels) . '已更新（保存即生效，无需审核）';
            }
            $audit['cost_pending'] = 1;
            $audit['cost_pending_hint'] = '供货价修改需平台审核，审核期间按原供货价结算';
            $audit['cost_pending_reason'] = $costPendingReason;
            $audit['pending_fields'] = array_keys($pendingMaterial);
            $audit['delivery_pending'] = 0;
            $audit['delivery_pending_hint'] = '';
        } elseif ($materialChanged && $auditRequired && !$hasEffectiveVersion) {
            // 还没有对外生效版本（草稿 / 已驳回 / 首次待审）：改资料仍走首次发布/重新提交审核；商品不上架。
            $extPatch['audit_status'] = self::AUDIT_PENDING;
            $extPatch['submit_time'] = $now;
            $extPatch['reject_reason'] = '';
            $productStatusPatch['status'] = 0;
            $productStatusPatch['is_show'] = 0;
            $audit['submitted'] = 1;
            $audit['audit_status'] = self::AUDIT_PENDING;
            $audit['audit_status_text'] = '待审核';
            $audit['next_action'] = 'wait_audit';
            $audit['message'] = '已保存并提交平台审核；审核通过前商品不会上架';
            if ($instantFields) {
                $audit['message'] .= '；' . implode('、', $instantLabels) . '已更新（保存即生效，无需审核）';
            }
        } elseif ($materialChanged && !$auditRequired) {
            // 免审核：直接通过（与旧链“免审核自动上架”同口径）
            $extPatch['audit_status'] = self::AUDIT_APPROVED;
            $extPatch['audit_time'] = $now;
            $extPatch['reject_reason'] = '';
            // 2026-12-21：免审核自动通过 → 标记「系统自动」，与人工审核（记审核人）/历史数据（NULL）区分
            $extPatch = array_merge($extPatch, ProductAuditOperatorService::systemColumns());
            $productStatusPatch['status'] = 1;
            $audit['auto_approved'] = 1;
            $audit['audit_status'] = self::AUDIT_APPROVED;
            $audit['audit_status_text'] = '已通过';
            $audit['next_action'] = 'none';
            $audit['message'] = $hasEffectiveVersion
                ? '资料已保存并生效'
                : '已保存（平台未开启商品审核，改动自动生效）';
        } else {
            // 已通过 / 在售商品改资料：直接保存生效，不重审、不下架
            $audit['next_action'] = 'none';
            $msgs = [];
            if ($materialChanged || $copyContent !== null) $msgs[] = '资料已保存并生效';
            if ($instantFields) $msgs[] = implode('、', $instantLabels) . '已更新（保存即生效，无需审核）';
            $audit['message'] = $msgs ? implode('；', $msgs) : '已保存';
        }
        if ($auditStatus === self::AUDIT_REJECTED && $materialChanged && !$hasEffectiveVersion) {
            $audit['resubmitted_from_rejected'] = 1;
        }

        // ---------- 3) 事务落库 + 审计 ----------
        $tx = Db::transaction(function () use (
            $pid, $productUpdate, $productStatusPatch, $extUpdate, $extPatch, $skuUpdates, $now,
            $operator, $reqMeta, $before, $changedFields, $p, $merId, $adminId, $audit, $materialChanged,
            $copyContent, $pendingMaterial, $usePending, $useMaterialPending, $useCostPending, $costPendingReason,
            $instantFields
        ) {
            if ($productUpdate) {
                Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->update($productUpdate);
            }
            if ($productStatusPatch) {
                Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->update($productStatusPatch);
            }
            $extAll = array_merge($extUpdate, $extPatch, ['update_time' => $now]);
            $extExists = Db::name('meishida_product_ext')->where('product_id', $pid)->find();
            if ($extExists) {
                Db::name('meishida_product_ext')->where('product_id', $pid)->update($extAll);
            } else {
                Db::name('meishida_product_ext')->insert(array_merge($extAll, ['product_id' => $pid]));
            }
            // 待审资料变更落 ext.pending_payload（与 ext 更新同事务；一商品一列 → 不产生双份）
            if ($pendingMaterial) {
                ProductMaterialPendingService::merge($pid, $pendingMaterial);
            }
            // 主图/图集已即时写主表：把历史 pending 里残留的同名键摘掉，
            // 否则将来该单「审核通过」时 apply() 会用过期图片覆盖掉这次刚改的新图。
            if ($instantFields) {
                ProductMaterialPendingService::dropFields($pid, $instantFields);
            }
            foreach ($skuUpdates as $vid => $patch) {
                Db::name('store_product_attr_value')->where('product_id', $pid)->where('value_id', $vid)->update($patch);
            }
            // C 端列表/搜索真源在 eb_store_spu（S.price/S.store_name/S.ot_price/S.status）：
            // 本入口是直接 UPDATE 主表 + SKU，不经 ProductRepository::edit（不会自动 baseUpdate），
            // 故必须显式回刷；失败只记日志、不回滚本单主表（PG：改价/改资料不能因索引同步失败而假失败）。
            app()->make(SpuSyncService::class)->safeSync($pid, $merId);

            // 2026-12-19 商品文案 5 段 · 详情：落 eb_store_product_content（type=0 段落 HTML，先清后写）。
            // 复用 MerchantProductRepository::saveContentText() → 与小程序的 <p> + htmlspecialchars 转义规则同源。
            // 2026-12-27：资料变更不再进待审区 → 详情直接写库生效（即使同一次还提交了供货价待审）。
            if ($copyContent !== null) {
                app()->make(MerchantProductRepository::class)->saveContentText($pid, $copyContent);
            }

            // 旧链业务日志（meishida_sima_log）
            try {
                Db::name('meishida_sima_log')->insert([
                    'uid' => $adminId, 'role' => 'merchant',
                    'action' => $audit['submitted'] === 1 ? 'merchant_product_submit' : 'merchant_product_save',
                    'product_id' => $pid,
                    'payload' => json_encode([
                        'changed' => $changedFields,
                        'audit' => $audit,
                        'source' => 'm6',
                    ], JSON_UNESCAPED_UNICODE),
                    'create_time' => $now,
                ]);
            } catch (\Throwable $e) {
            }

            $fresh = Db::name('store_product')->where('product_id', $pid)->find() ?: [];
            $freshExt = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
            $after = [];
            foreach ($changedFields as $f) {
                if (strpos($f, 'sku:') === 0) {
                    $vid = (int)substr($f, 4);
                    $row = Db::name('store_product_attr_value')->where('value_id', $vid)->find() ?: [];
                    $after[$f] = ['price' => (float)($row['price'] ?? 0), 'cost' => (float)($row['cost'] ?? 0), 'stock' => (int)($row['stock'] ?? 0)];
                    continue;
                }
                // M1 双轨：资料字段的新值只在待审区，主表/内容表仍是旧值 ——
                // 审计必须如实记「待审新值」（字段@pending），否则会把"没生效"误记成"已生效"。
                if ($pendingMaterial && $f === 'content_text'
                    && array_key_exists(ProductMaterialPendingService::CONTENT_KEY, $pendingMaterial)) {
                    $after[$f . '@pending'] = (string)($copyContent ?? '');
                    continue;
                }
                if ($pendingMaterial && (
                    array_key_exists('product_advantage', $pendingMaterial)
                    || array_key_exists('fit_store', $pendingMaterial)
                    || array_key_exists('recommend_way', $pendingMaterial)
                )) {
                    $after[$f . '@pending'] = [
                        'advantage' => (string)($pendingMaterial['product_advantage'] ?? ''),
                        'fit_store' => (string)($pendingMaterial['fit_store'] ?? ''),
                        'recommend' => (string)($pendingMaterial['recommend_way'] ?? ''),
                    ];
                    continue;
                }
                if ($pendingMaterial && array_key_exists($f, $pendingMaterial)) {
                    $after[$f . '@pending'] = $pendingMaterial[$f];
                    continue;
                }
                // 2026-12-19 商品文案 5 段：不在主表也不在 ext 同名键里，单独取 after 快照
                if ($f === 'content_text') {
                    $after[$f] = $this->contentTextOfProduct($pid);
                    continue;
                }
                if ($f === 'product_params') {
                    $after[$f] = [
                        'advantage' => (string)($freshExt['product_advantage'] ?? ''),
                        'fit_store' => (string)($freshExt['fit_store'] ?? ''),
                        'recommend' => (string)($freshExt['recommend_way'] ?? ''),
                    ];
                    continue;
                }
                if (isset($fresh[$f]) || array_key_exists($f, $fresh)) {
                    $after[$f] = $this->normalizeValue($f, $fresh[$f]);
                } elseif (array_key_exists($f, $freshExt)) {
                    $after[$f] = $this->normalizeValue($f, $freshExt[$f]);
                }
            }

            V6WriteSupport::audit(
                'product.merchant.update',
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($fresh['bar_code'] ?? '')],
                    'before' => $before,
                    'after' => $after,
                    'merchant_id' => $merId,
                    'remark' => '商户编辑商品（' . V6WriteSupport::cut((string)($fresh['store_name'] ?? ''), 40) . '）'
                        . '：' . implode('、', array_slice($changedFields, 0, 6))
                        . (count($changedFields) > 6 ? ' 等 ' . count($changedFields) . ' 项' : ''),
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'merchant']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'update'],
                true
            );

            return ['store_product' => $fresh, 'ext' => $freshExt];
        });

        $fresh = is_array($tx['store_product'] ?? null) ? $tx['store_product'] : [];
        $freshExt = is_array($tx['ext'] ?? null) ? $tx['ext'] : [];
        $finalAuditStatus = (int)($freshExt['audit_status'] ?? $audit['audit_status']);
        $audit['audit_status'] = $finalAuditStatus;
        $audit['audit_status_text'] = self::AUDIT_STATUS_TEXT[$finalAuditStatus] ?? '';
        // 回执 audit 块（前端 parseCostAuditAck 唯一判定口）：closure 内改的 $audit 不会带出来，这里按最终状态补齐
        $audit['cost_pending'] = $useCostPending ? 1 : 0;
        $audit['cost_pending_hint'] = $useCostPending ? '供货价修改需平台审核，审核期间按原供货价结算' : '';
        $audit['cost_pending_reason'] = $costPendingReason;
        $audit['pending_fields'] = array_keys((array)$pendingMaterial);
        $audit['delivery_pending'] = array_key_exists('delivery_way', (array)$pendingMaterial) ? 1 : 0;
        $audit['delivery_pending_hint'] = $audit['delivery_pending']
            ? '配送方式变更需平台审核，审核期间买家仍按原配送方式下单，商品不会下架'
            : '';
        if ($useCostPending) {
            $audit['kept_online'] = 1;
            $audit['next_action'] = 'wait_audit';
        }

        return [
            'product_id' => $pid,
            'mer_id' => $merId,
            'changed_fields' => array_values(array_unique($changedFields)),
            'changed_count' => count(array_unique($changedFields)),
            'material_changed' => $materialChanged ? 1 : 0,
            // 2026-12-27：只有供货价进待审区；资料变更已直接写主库生效
            'kept_online' => ((int)($fresh['is_show'] ?? 0) === 1) ? 1 : 0,
            'cost_pending' => $useCostPending ? 1 : 0,
            'cost_pending_hint' => $useCostPending ? '供货价修改需平台审核，审核期间按原供货价结算' : '',
            'cost_pending_reason' => $costPendingReason,
            'pending_cost' => $useCostPending ? ProductMaterialPendingService::pendingCostOf($pid) : null,
            'pending_fields' => array_keys($pendingMaterial),
            // 2026-12-20 13:35 免审口径：主图/图集已即时写主表 + 同步 SPU，这里如实回执给前端
            'instant_fields' => $instantFields,
            'instant_labels' => $instantLabels,
            'instant_applied' => $instantFields ? 1 : 0,
            'instant_message' => $instantFields
                ? implode('、', $instantLabels) . '已更新（保存即生效，无需审核）'
                : '',
            'pending_pending' => $pendingMaterial ? ProductMaterialPendingService::load($pid) : [],
            // 2026-12-20 配送方式：本次是否有「待审的配送方式变更」+ 审核期口径提示（前端据此提示，不猜）
            'delivery_pending' => array_key_exists('delivery_way', (array)$pendingMaterial) ? 1 : 0,
            'delivery_pending_hint' => array_key_exists('delivery_way', (array)$pendingMaterial)
                ? '配送方式变更需平台审核，审核期间买家仍按原配送方式下单，商品不会下架'
                : '',
            // G6：缺供货价提示（不拦保存，只提醒补录；补录进平台审核）
            'missing_cost' => (round((float)($fresh['cost'] ?? 0), 2) <= 0) ? 1 : 0,
            'missing_cost_hint' => (round((float)($fresh['cost'] ?? 0), 2) <= 0)
                ? '该商品缺供货价，请补录（补录将进入平台审核）' : '',
            'product' => [
                'store_name' => (string)($fresh['store_name'] ?? ''),
                // 2026-12-19 商品文案 5 段（保存后回读值，供前端「保存→回读断言」直接比对）
                'store_info' => (string)($fresh['store_info'] ?? ''),
                'content_text' => $this->contentTextOfProduct($pid),
                'product_params' => [
                    'advantage' => (string)($freshExt['product_advantage'] ?? ''),
                    'fit_store' => (string)($freshExt['fit_store'] ?? ''),
                    'recommend' => (string)($freshExt['recommend_way'] ?? ''),
                ],
                'keyword' => (string)($fresh['keyword'] ?? ''),
                'delivery_way' => (string)($fresh['delivery_way'] ?? ''),
                'unit_name' => (string)($fresh['unit_name'] ?? ''),
                'cate_id' => (int)($fresh['cate_id'] ?? 0),
                'price' => V6WriteSupport::cut((string)($fresh['price'] ?? ''), 16),
                'cost' => V6WriteSupport::cut((string)($fresh['cost'] ?? ''), 16),
                'stock' => (int)($fresh['stock'] ?? 0),
                'status' => (int)($fresh['status'] ?? 0),
                'status_text' => self::AUDIT_STATUS_TEXT[$finalAuditStatus] ?? '',
                'is_show' => (int)($fresh['is_show'] ?? 0),
                'image' => (string)($fresh['image'] ?? ''),
                'is_price_negotiable' => (int)($fresh['is_price_negotiable'] ?? 0),
            ],
            'audit' => $audit,
            'operator' => ['merchant_admin_id' => $adminId, 'account' => $operator['account']],
        ];
    }

    // ==================================================================
    // 校验 / 归一
    // ==================================================================

    private function validateField(string $field, array $rule, $raw)
    {
        $type = (string)($rule['type'] ?? 'str');
        switch ($type) {
            case 'str':
                $val = trim((string)$raw);
                $max = (int)($rule['max'] ?? 255);
                if ($field === 'store_name' && $val === '') {
                    throw new ValidateException('商品名称不能为空');
                }
                // 2026-12-24 老板口径：售卖单位必填（本次显式提交空串/纯空白 → 拒绝，不再静默写空）
                if ($field === 'unit_name' && $val === '') {
                    throw new ValidateException('售卖单位不能为空');
                }
                if (V6WriteSupport::cut($val, $max) !== $val) {
                    throw new ValidateException('长度不能超过 ' . $max . ' 个字符');
                }
                return $val;
            case 'cate':
                $val = (int)$raw;
                if ($val <= 0) throw new ValidateException('分类不能为空');
                $exists = Db::name('store_category')->where('store_category_id', $val)->where('is_show', 1)->value('store_category_id');
                if (!$exists) throw new ValidateException('分类不存在或已停用');
                return $val;
            case 'image':
                $val = trim((string)$raw);
                if ($val !== '' && !$this->isSafeImageUrl($val)) throw new ValidateException('图片地址不合法');
                if (V6WriteSupport::cut($val, (int)($rule['max'] ?? 256)) !== $val) throw new ValidateException('图片地址过长');
                return $val;
            case 'images':
                $val = trim((string)$raw);
                if ($val !== '') {
                    $items = array_values(array_filter(array_map('trim', explode(',', $val))));
                    if (count($items) > 10) throw new ValidateException('最多 10 张图');
                    foreach ($items as $one) {
                        if (!$this->isSafeImageUrl($one)) throw new ValidateException('图片地址不合法');
                    }
                }
                if (V6WriteSupport::cut($val, (int)($rule['max'] ?? 2000)) !== $val) throw new ValidateException('图片列表过长');
                return $val;
            case 'price':
                if (!is_numeric($raw)) throw new ValidateException('售价必须是数字');
                $val = round((float)$raw, 2);
                if ($val <= 0) throw new ValidateException('售价必须大于 0');
                if ($val > 99999999.99) throw new ValidateException('售价超出上限');
                return $val;
            case 'cost':
                if (!is_numeric($raw)) throw new ValidateException('供货价必须是数字');
                $val = round((float)$raw, 2);
                // 2026-12-20 P0：供货价 = 分润/毛利基数，必填且必须 >0
                if ($val <= 0) throw new ValidateException('请填写供货价（必须大于 0 元）');
                if ($val > 99999999.99) throw new ValidateException('供货价超出上限');
                return $val;
            case 'stock':
                if (!is_numeric($raw)) throw new ValidateException('库存必须是数字');
                $val = (int)$raw;
                if ($val < 0) throw new ValidateException('库存不能为负');
                return $val;
            case 'int':
                if (!is_numeric($raw)) throw new ValidateException('必须是整数');
                return (int)$raw;
            case 'bool':
                $s = (string)$raw;
                if (!in_array($s, ['0', '1', 'true', 'false'], true)) throw new ValidateException('只能是 0 或 1');
                return ($s === '1' || $s === 'true') ? 1 : 0;
            case 'delivery':
                // 配送方式：1=到店自提 2=快递 3=同城配送。
                // 2026-12-20：归一化**复用** V6MerchantProductPublishService::normalizeDeliveryWay() 唯一真源
                //（旧实现在这里又抄了一遍，且对非法值静默丢弃 → 商户以为改了、其实没改）；
                // 非法值 / 一个合法值都没有 → 400 PARAM_INVALID（与 create/update 通道同口径）。
                try {
                    $way = V6MerchantProductPublishService::normalizeDeliveryWay($raw);
                } catch (V6WriteException $e) {
                    throw new ValidateException($e->getMessage());
                }
                if ($way === '') {
                    throw new ValidateException('配送方式至少选 1 种（到店自提 / 快递 / 同城配送）');
                }
                return $way;
        }
        throw new ValidateException('不支持的字段类型');
    }

    /**
     * 详情当前纯文本（读 eb_store_product_content，与小程序 detail / 仓储 contentTextOf() 同一条转换规则）。
     * 只用于「变更检测 / 审计 before-after 快照 / 保存后回读」，异常一律降级为空串（不阻断保存主流程）。
     */
    private function contentTextOfProduct(int $pid): string
    {
        try {
            return app()->make(MerchantProductRepository::class)->contentTextOf($pid);
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function isSafeImageUrl(string $url): bool
    {
        if (strlen($url) > 1000) return false;
        if (strpos($url, '/') === 0) return true;
        if (preg_match('#^https?://[^\s\'"<>]+$#i', $url)) return true;
        return false;
    }

    private function strOrEmpty($raw, int $max): string
    {
        $val = trim((string)$raw);
        return V6WriteSupport::cut($val, $max);
    }

    private function normalizeValue(string $field, $v)
    {
        if (in_array($field, ['price', 'cost'], true)) return round((float)$v, 2);
        if (in_array($field, ['stock', 'cate_id', 'sort', 'is_price_negotiable', 'is_import'], true)) return (int)$v;
        return (string)$v;
    }

    private function sameValue($a, $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float)$a - (float)$b) < 0.00001;
        }
        return (string)$a === (string)$b;
    }
}
