<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户商品「从零发布」服务（新建 / 编辑 / 提交审核 / 草稿箱 / 类目树）
// +----------------------------------------------------------------------
// | 交付：fe-merchant-publish / 03-be补丁（未部署）
// |
// | 设计原则（复用已上线内核，不另造一套）：
// |   1) 新建/编辑/提交审核全部复用小程序同源的
// |      app\common\repositories\meishida\MerchantProductRepository
// |      ::createProduct / ::updateProduct / ::publish
// |      —— 该内核已处理：CRMEB ProductRepository 校验落库（store_product + attr + attr_value + SPU）、
// |      渠道分类 cate_code（msd_cate_def 校验）、档位价（eb_product_tier_price）、
// |      合规 5+2（eb_meishida_product_ext）、质量分、审核状态机、通知。
// |   2) 越权红线：mer_id 只取 token 上下文（V6MerchantAuthMiddleware 注入的 v6Merchant）。
// |      请求体出现 mer_id 且与 token 不一致 → 403 TENANT_MISMATCH（fail-closed）。
// |   3) 幂等 + 审计 + 事务：V6WriteSupport::run（幂等账本 eb_meishida_v6_write_log）
// |      + V6WriteSupport::audit（统一审计 eb_msd_operation_log，must=true → 审计失败回滚）。
// |   4) 不许假成功：写操作完成后一律**回读**数据库，回读不一致 → 500 READBACK_MISMATCH。
// |   5) 参数缺失一律 400 + data.missing[]（字段 key + 中文名），不猜、不兜底。
// |
// | 审核状态口径（与 eb_meishida_product_ext.audit_status 一致）：
// |      0 草稿   1 待审核   2 已驳回   3 已通过
// |   草稿(0)/驳回(2) → 允许改全部字段；待审(1)/已通过(3) → 仅允许改价格/库存/成本（fail-closed）。
// |
// | P0-20261219 真缺陷修复（identity-publish-fix）：
// |   生产真实商户 `eb_merchant_admin.uid` 为空时，旧 `uidOf()` 直接 403 MISSING_MERCHANT_IDENTITY，
// |   导致「发布商品」整条链路不可用。修复口径（不放宽任何既有校验）：
// |     · uid>0            → 完全走原有 uid + eb_meishida_merchant_staff 校验（行为不变）；
// |     · uid=0 且 level=0 → 视为「店主主账号」，按 merchant_admin_id + token mer_id 放行，
// |                           标记 identity_source=admin；仓储层用显式 owner 适配器
// |                           V6OwnerMerchantProductRepository（仅本服务可实例化，基类不放开）；
// |     · 其它（子账号 uid=0 / 跨店 / 上下文不可信）→ 仍 403 MISSING_MERCHANT_IDENTITY（fail-closed）。
// |   审计：operator_type=merchant_admin + admin_id=merchant_admin_id 原样保留；remark 追加身份来源，
// |         uid 为空也能完整追溯「谁发布的」。
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\V6OwnerMerchantProductRepository;
use app\common\service\meishida\SpuSyncService;
use app\common\services\meishida\ProductAuditConfig;
use app\common\services\meishida\MerchantLocalDeliveryService;
use app\common\services\meishida\ProductMaterialPendingService;
use app\common\services\meishida\ProductPublishGuardService;
use app\common\services\meishida\SkuNameService;
use app\common\services\meishida\SkuUnitService;
use app\common\repositories\store\product\SpuRepository;
use app\common\services\v6\V6ProductDeleteService;
use app\common\services\v6\V6ProductService;
use app\common\services\v6\V6Support;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class V6MerchantProductPublishService
{
    // 审核状态（与 MerchantProductRepository 常量同值）
    const AUDIT_DRAFT = 0;
    const AUDIT_PENDING = 1;
    const AUDIT_REJECTED = 2;
    const AUDIT_APPROVED = 3;

    const AUDIT_STATUS_TEXT = [
        self::AUDIT_DRAFT => '草稿',
        self::AUDIT_PENDING => '待审核',
        self::AUDIT_REJECTED => '已驳回',
        self::AUDIT_APPROVED => '已通过',
    ];

    /** 新建（存草稿）最低必填：后端 ProductRepository::checkParams 硬约束，缺一即无法落库 */
    const CREATE_REQUIRED = [
        'store_name' => '商品名称',
        'cate_id' => '商品分类',
        'image' => '商品主图',
    ];

    /** 提交审核前合规必填（与平台闸门同口径：2026-12-23 老板口径 3 项） */
    // 2026-12-19 老板口径：产地/生产商改选填（小商户常拿不到），SC/执行标准沿用选填
    // 2026-12-20 老板拍板：三层同改（本类 + ProductSchemaService + 小程序/PC 页面）
    // 2026-12-23 老板最终口径：提交审核只卡 保质期 / 储存温度（贮存条件）两项（包装图改选填，不做提交阻塞）；
    //   净含量、产地、生产商、SC、执行标准（含产品标准证号）、品种、品牌等全部留空不拦（选填）。
    const COMPLIANCE_REQUIRED = [
        'shelf_life' => '保质期',
        'storage' => '储存温度（贮存条件）',
    ];

    /** 合规外部 key → eb_meishida_product_ext 列名 */
    const COMPLIANCE_COLUMN = [
        'producer' => 'producer',
        'license_no' => 'license_no',
        'net_content' => 'net_content',
        'shelf_life' => 'shelf_life',
        'exec_standard' => 'exec_standard',
        'origin' => 'origin',
        'storage' => 'storage_temp',
        'storage_temp' => 'storage_temp',
        'packaging_image' => 'packaging_image',
        'import_docs' => 'import_docs',
        'is_import' => 'is_import',
        'brand_name' => 'brand_name',
        'variety' => 'variety',
        'standard_no' => 'standard_no',
        'box_spec' => 'box_spec',
    ];

    /** 待审/已通过时允许改的字段（fail-closed：其它一律 409） */
    const PRICE_STOCK_FIELDS = ['price', 'stock', 'cost', 'skus', 'tiers', 'save_type', 'request_id', 'idempotency_key', 'note'];

    /**
     * SKU 级可保存字段白名单（2026-12-23 B1：每个规格自己的规格名称 / 售卖单位 / 包装规格；
     * 2026-12-30 B2：新增逐规格净重 weight，商户端规格表可直接维护）。
     * 不在此列的 SKU 字段一律忽略（老端多传 ot_price 等不报错、不落库）。
     */
    const SKU_PATCH_FIELDS = ['price', 'stock', 'cost', 'sku', 'unit', 'box_spec', 'weight'];
    /**
     * 「资料类」字段白名单：只有出现在这里的键才视为「改了资料」→ 待审/已通过时 409。
     * 用白名单而不是「payload 里所有键取反」，是因为 TP 会把路由变量（id/controller/action）合并进 param()，
     * 用取反会把 'id' 误判成资料字段（演练实测踩过：待审改价被 409 FIELDS_LOCKED forbidden=["id"]）。
     */
    const FULL_EDIT_FIELDS = [
        'store_name', 'cate_id', 'cate_code', 'cate_l1_code', 'image', 'slider_images', 'slider_image', 'subtitle',
        'store_info', 'keyword', 'unit', 'unit_name', 'brand', 'brand_id', 'packshot', 'packaging_image', 'attrs',
        'attr', 'attrValue', 'compliance', 'delivery_ways', 'delivery_way', 'spec_type', 'bar_code', 'ot_price',
        'mer_id', 'variety', 'standard_no', 'box_spec', 'is_import', 'import_docs', 'storage_temp', 'producer',
        'license_no', 'net_content', 'shelf_life', 'exec_standard', 'origin',
        // 2026-12-19 商品文案 5 段（详情 + 产品优势/适合门店/推荐做法）：字段名与小程序完全一致。
        // 加进「资料类」白名单 → 待审(1)/已通过(3) 时改这些字段被 409 FIELDS_LOCKED 拦下（fail-closed），
        // 不会出现「悄悄改了文案却不重新审核」的漏洞；与名称/图片/详情同口径。
        'content_text', 'product_params',
    ];

    /** 商品详情文本上限（与 MerchantProductRepository::CONTENT_MAX 同值） */
    const CONTENT_MAX = 2000;

    // ==================================================================
    // 新建
    // ==================================================================

    /**
     * POST /m6/api/product/create
     * @return array 已回读的真实结果（product_id 等）
     */
    public function create(array $payload, array $ctx, int $merId): array
    {
        $identity = $this->identityOf($ctx, $merId); // P0：uid 为空时按店主主账号放行（identity_source=admin）
        $uid = (int)$identity['uid'];
        $adminId = (int)$identity['merchant_admin_id'];
        $this->assertTenant($payload, $merId);
        $merId = $this->assertWriteScope($ctx, $merId, $uid); // F-1：mer_id 只认 token，且必须在 uid 绑定集合内

        $saveType = $this->saveTypeOf($payload);
        [$repoPayload, $meta] = $this->buildProductPayload($payload, $merId, 0, $saveType);
        // F-1（2026-12-20 修复）：显式把 token 的 mer_id 透传给仓储。
        //   修复前其余字段齐了、唯独没有 mer_id → MerchantProductRepository::createProduct() 里
        //   staff($uid, 0) 按 `role asc,id asc` 取该 uid 名下的第一条员工行；一账号多店（uid18 ∈ mer43+mer46）
        //   时取到 mer46 → 商品建到别家店 → readBack(token mer=43) 抛 403 TENANT_MISMATCH → 事务回滚（fail-closed 但用户侧「发布不了」）。
        $repoPayload['mer_id'] = $merId;
        $operator = V6WriteSupport::merchantOperator($ctx);
        $repo = $this->repoFor($identity, $merId);

        $out = Db::transaction(function () use ($uid, $repo, $repoPayload, $merId, $adminId, $saveType, $operator, $meta, $identity) {
            try {
                $res = $repo->createProduct($uid, $repoPayload);
            } catch (ValidateException $e) {
                throw new V6WriteException(400, 'PARAM_INVALID', $e->getMessage(), ['field' => $this->guessField((string)$e->getMessage())]);
            }
            $pid = (int)($res['product_id'] ?? 0);
            if ($pid <= 0) {
                throw new V6WriteException(500, 'CREATE_FAILED', '商品创建失败：后端未返回商品 ID');
            }
            // 回读（不许假成功）
            $read = $this->readBack($merId, $pid);

            $auditRes = ['submitted' => 0];
            if ($saveType === 'submit') {
                $missing = $this->complianceMissing($read['ext']);
                if ($missing) {
                    throw new V6WriteException(400, 'COMPLIANCE_MISSING', '预包装合规信息未填完整，暂不能提交审核：'
                        . implode('、', array_column($missing, 'name')), ['missing' => $missing]);
                }
                try {
                    $auditRes = $repo->publish($uid, $pid);
                } catch (ValidateException $e) {
                    throw new V6WriteException(400, 'SUBMIT_BLOCKED', $e->getMessage(), ['field' => $this->guessField((string)$e->getMessage())]);
                }
                $read = $this->readBack($merId, $pid);
                $this->assertAuditStateAfterSubmit($read, true);
            }

            V6WriteSupport::audit(
                'product.merchant.create',
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($read['product']['bar_code'] ?? '')],
                    'after' => [
                        'store_name' => (string)($read['product']['store_name'] ?? ''),
                        'cate_id' => (int)($read['product']['cate_id'] ?? 0),
                        'cate_code' => (string)($read['product']['cate_code'] ?? ''),
                        'spec_type' => (int)($read['product']['spec_type'] ?? 0),
                        'sku_count' => (int)$read['sku_count'],
                        'tier_count' => (int)$read['tier_count'],
                        'save_type' => $saveType,
                    ],
                    'merchant_id' => $merId,
                    'remark' => '商户新建商品（' . V6WriteSupport::cut((string)($read['product']['store_name'] ?? ''), 40) . '）· '
                        . ($saveType === 'submit' ? '保存并提交审核' : '存草稿') . $this->identityRemark($identity),
                ],
                array_merge(V6WriteSupport::requestMeta(), ['operator' => $operator, 'source' => 'merchant']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'create'],
                true
            );

            return [
                'product_id' => $pid,
                'mer_id' => $merId,
                'save_type' => $saveType,
                'audit_status' => (int)$read['audit_status'],
                'audit_status_text' => self::AUDIT_STATUS_TEXT[(int)$read['audit_status']] ?? '',
                'is_show' => (int)($read['product']['is_show'] ?? 0),
                'next_action' => (int)$read['audit_status'] === self::AUDIT_PENDING ? 'wait_audit' : 'go_on',
                'in_audit_queue' => (int)$read['audit_status'] === self::AUDIT_PENDING ? 1 : 0,
                'auto_approved' => (int)$read['audit_status'] === self::AUDIT_APPROVED ? 1 : 0,
                'audit_switch_on' => ProductAuditConfig::required() ? 1 : 0,
                'product' => $read['product'],
                'sku_count' => (int)$read['sku_count'],
                'tier_count' => (int)$read['tier_count'],
                'filter_ignored' => $meta['filter_ignored'] ?? [],
                'compliance_missing' => $this->complianceMissing($read['ext']),
                'operator' => $this->operatorOut($operator, $identity),
                'readback' => 1,
            ];
        });

        return $out;
    }

    // ==================================================================
    // 编辑
    // ==================================================================

    /**
     * POST /m6/api/product/update/:id
     * - 草稿(0)/已驳回(2)：允许改全部字段（走同一套内核，等于「重新保存」）
     * - 待审核(1)/已通过(3)：仅允许改价格/库存/成本（其余字段出现即 409，fail-closed）
     */
    public function update(array $payload, array $ctx, int $merId, int $productId): array
    {
        $identity = $this->identityOf($ctx, $merId);
        $uid = (int)$identity['uid'];
        $adminId = (int)$identity['merchant_admin_id'];
        $this->assertTenant($payload, $merId);
        $merId = $this->assertWriteScope($ctx, $merId, $uid); // F-1：mer_id 只认 token
        if ($productId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少商品 ID', ['field' => 'id']);
        }
        $before = $this->readBack($merId, $productId);
        $status = (int)$before['audit_status'];
        $operator = V6WriteSupport::merchantOperator($ctx);
        $repo = $this->repoFor($identity, $merId);
        $editable = in_array($status, [self::AUDIT_DRAFT, self::AUDIT_REJECTED], true);

        if (!$editable) {
            $forbidden = [];
            foreach ($payload as $k => $v) {
                if (in_array($k, self::PRICE_STOCK_FIELDS, true)) continue;
                // 只把「资料类白名单」里的键算作违规；框架注入的路由变量（id 等）一律忽略
                if (in_array($k, self::FULL_EDIT_FIELDS, true)) $forbidden[] = (string)$k;
            }
            if ($forbidden) {
                throw new V6WriteException(409, 'FIELDS_LOCKED',
                    '该商品当前状态为「' . (self::AUDIT_STATUS_TEXT[$status] ?? (string)$status)
                    . '」，只能修改价格/库存/成本；如需改资料请驳回后重新编辑',
                    ['allowed' => ['price', 'stock', 'cost', 'skus', 'tiers'], 'forbidden' => $forbidden]
                );
            }
            return $this->patchPriceStock($payload, $before, $merId, $adminId, $operator, $identity, $ctx);
        }

        // 全量保存（草稿/驳回）
        [$repoPayload, $buildMeta] = $this->buildProductPayload($payload, $merId, $productId, 'draft');
        // F-1（2026-12-20 修复）：显式透传 token mer_id（同 create）。缺这一行时多店账号编辑也会落到别家店。
        $repoPayload['mer_id'] = $merId;
        // 2026-12-20 P0 + G8：有「对外生效版本」（在售 或 已通过）的商品走「全量保存」时改供货价，
        // 同样只进待审区 —— 否则「驳回后重新编辑 / 已下架后编辑」会成为绕过审核直改分润基数的旁路。
        $costPendingFull = [];
        $auditRequiredNow = ProductAuditConfig::required();
        $pendingSupportedNow = ProductMaterialPendingService::supported();
        $reviewRequiredNow = ProductMaterialPendingService::costReviewRequired(
            (int)($before['audit_status'] ?? 0),
            (int)($before['product']['is_show'] ?? 0)
        );
        $costPendingReason = '';
        $pendingCostCandidate = $this->costChangedInPayload($repoPayload, $before);
        $costWillChange = !empty($pendingCostCandidate);
        if ($costWillChange) {
            // G5：改供货价需要改价权限（店主/产品改价码）
            $this->assertCostPerm($ctx, $identity);
        }
        if ($costWillChange && $auditRequiredNow && $reviewRequiredNow && $pendingSupportedNow) {
            [$repoPayload, $costPendingFull] = $this->splitCostForPending($repoPayload, $before);
        } elseif ($costWillChange) {
            $costPendingReason = !$auditRequiredNow
                ? 'audit_disabled'
                : (!$pendingSupportedNow ? 'pending_not_supported' : 'no_effective_version');
        }
        $out = Db::transaction(function () use ($uid, $repo, $repoPayload, $merId, $adminId, $productId, $operator, $payload, $identity, $costPendingFull, $costPendingReason, $buildMeta, $before) {
            try {
                $res = $repo->updateProduct($uid, $productId, $repoPayload);
            } catch (ValidateException $e) {
                throw new V6WriteException(400, 'PARAM_INVALID', $e->getMessage(), ['field' => $this->guessField((string)$e->getMessage())]);
            }
            $read = $this->readBack($merId, $productId);

            // 在售商品全量保存里的供货价：写入待审区（主表/SKU 刚被写回旧值），并转待审
            if (!empty($costPendingFull)) {
                ProductMaterialPendingService::lock($productId);
                ProductMaterialPendingService::merge($productId, $costPendingFull);
                $extPatchCost = [
                    'audit_status' => self::AUDIT_PENDING,
                    'submit_time' => V6WriteSupport::now(),
                    'reject_reason' => '',
                    'update_time' => V6WriteSupport::now(),
                ];
                $hasExtCost = Db::name('meishida_product_ext')->where('product_id', $productId)->find();
                if ($hasExtCost) {
                    Db::name('meishida_product_ext')->where('product_id', $productId)->update($extPatchCost);
                } else {
                    Db::name('meishida_product_ext')->insert(array_merge($extPatchCost, ['product_id' => $productId]));
                }
                $read = $this->readBack($merId, $productId);
            }

            $auditRes = ['submitted' => 0];
            if ($this->saveTypeOf($payload) === 'submit') {
                $missing = $this->complianceMissing($read['ext']);
                if ($missing) {
                    throw new V6WriteException(400, 'COMPLIANCE_MISSING', '预包装合规信息未填完整，暂不能提交审核：'
                        . implode('、', array_column($missing, 'name')), ['missing' => $missing]);
                }
                try {
                    $auditRes = $repo->publish($uid, $productId);
                } catch (ValidateException $e) {
                    throw new V6WriteException(400, 'SUBMIT_BLOCKED', $e->getMessage(), ['field' => $this->guessField((string)$e->getMessage())]);
                }
                $read = $this->readBack($merId, $productId);
                $this->assertAuditStateAfterSubmit($read, true);
            }

            V6WriteSupport::audit(
                'product.merchant.update',
                [
                    'target' => ['type' => 'product', 'id' => $productId, 'sn' => (string)($read['product']['bar_code'] ?? '')],
                    'before' => [
                        'store_name' => (string)($before['product']['store_name'] ?? ''),
                        'cate_id' => (int)($before['product']['cate_id'] ?? 0),
                        'cate_code' => (string)($before['product']['cate_code'] ?? ''),
                        'sku_count' => (int)($before['sku_count'] ?? 0),
                        'tier_count' => (int)($before['tier_count'] ?? 0),
                    ],
                    'after' => [
                        'store_name' => (string)($read['product']['store_name'] ?? ''),
                        'cate_id' => (int)($read['product']['cate_id'] ?? 0),
                        'cate_code' => (string)($read['product']['cate_code'] ?? ''),
                        'sku_count' => (int)$read['sku_count'],
                        'tier_count' => (int)$read['tier_count'],
                    ],
                    'merchant_id' => $merId,
                    'remark' => '商户编辑商品（' . V6WriteSupport::cut((string)($read['product']['store_name'] ?? ''), 40) . '）'
                        . $this->identityRemark($identity),
                ],
                array_merge(V6WriteSupport::requestMeta(), ['operator' => $operator, 'source' => 'merchant']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'update'],
                true
            );

            return [
                'product_id' => $productId,
                'mer_id' => $merId,
                'save_type' => $this->saveTypeOf($payload),
                'audit_status' => (int)$read['audit_status'],
                'audit_status_text' => self::AUDIT_STATUS_TEXT[(int)$read['audit_status']] ?? '',
                'is_show' => (int)($read['product']['is_show'] ?? 0),
                'message' => (string)($res['message'] ?? '已保存'),
                'product' => $read['product'],
                'sku_count' => (int)$read['sku_count'],
                'tier_count' => (int)$read['tier_count'],
                'filter_ignored' => $meta['filter_ignored'] ?? [],
                'compliance_missing' => $this->complianceMissing($read['ext']),
                'cost_pending' => !empty($costPendingFull) ? 1 : 0,
                'cost_pending_hint' => !empty($costPendingFull) ? '供货价修改需平台审核，审核期间按原供货价结算' : '',
                'cost_pending_reason' => $costPendingReason,
                'pending_cost' => !empty($costPendingFull) ? ProductMaterialPendingService::pendingCostOf($productId) : null,
                'missing_cost' => (int)($buildMeta['missing_cost'] ?? 0),
                'missing_cost_hint' => (int)($buildMeta['missing_cost'] ?? 0)
                    ? '该商品缺供货价，请补录（补录将进入平台审核）' : '',
                'operator' => $this->operatorOut($operator, $identity),
                'readback' => 1,
            ];
        });

        return $out;
    }

    /**
     * 待审/已通过商品：只改价格/库存/成本（不走 updateProduct，避免把内容变更误判成复审/下架）。
     * 支持：
     *   { price?, stock?, cost?, skus?: [{value_id 或 unique, price?, stock?, cost?}] }
     * 单规格未传 skus 时，商品级价格/库存同步写唯一 SKU 行（避免主表与 SKU 不一致）；
     * 多规格必须显式传 skus（否则 400，拒绝含糊状态）。
     *
     * 2026-12-20 P0（供货价审核）：售价/库存仍「即时生效、不重审」；**供货价（cost）不再即时生效**——
     *   在售 + 平台需审核 + 待审区可用 时，新供货价只进 eb_meishida_product_ext.pending_payload，
     *   主表/SKU 保持旧值（分润 ProfitCalcRepository::skuCosts() 读的就是这两张表 → 审核期间基数仍是旧值），
     *   平台审核通过后 apply() 才落新值。同一请求里若同时改了售价/库存，售价/库存照旧立刻生效，
     *   响应里分别告诉商户「哪些已生效 / 哪些在审核」。
     */
    private function patchPriceStock(array $payload, array $before, int $merId, int $adminId, array $operator, array $identity, array $ctx = []): array
    {
        $pid = (int)$before['product']['product_id'];
        // 2026-12-23 B1：SKU 级 unit / box_spec（DDL 未上时不写这两列，读侧回退商品级，接口不 500）
        $unitColsReady = SkuUnitService::available();
        $skuRows = Db::name('store_product_attr_value')->where('product_id', $pid)
            ->field('value_id,unique,sku,detail,weight,price,cost,stock,is_show' . ($unitColsReady ? ',unit,box_spec' : ''))
            ->select()->toArray();
        $visible = array_values(array_filter($skuRows, static fn($r) => (int)$r['is_show'] === 1));
        $specType = (int)$before['product']['spec_type'];
        // 2026-12-27：在售/待审商品允许改规格结构（增行 / 删行 / 改规格名），走独立通道
        if (isset($payload['skus']) && is_array($payload['skus']) && $payload['skus']
            && $this->isSkuStructureChange($payload['skus'], $skuRows)) {
            return $this->patchSkuStructure($payload, $before, $merId, $adminId, $operator, $identity, $skuRows, $unitColsReady);
        }
        $patch = [];        // 即时生效：售价 / 库存（商品级）
        $skuPatch = [];     // 即时生效：售价 / 库存（SKU 级）
        $costPatch = null;  // 供货价（商品级）新值 —— 需平台审核，绝不直接写主表
        $skuCostPatch = []; // 供货价（SKU 级）新值 —— 需平台审核
        $errors = [];
        foreach (['price', 'stock', 'cost'] as $f) {
            if (!array_key_exists($f, $payload)) continue;
            $v = $payload[$f];
            if (!is_numeric($v)) {
                $errors[$f] = ($f === 'stock' ? '库存' : ($f === 'price' ? '售价' : '供货价')) . '必须是数字';
                continue;
            }
            if ($f === 'stock') {
                $n = (int)$v;
                if ($n < 0) $errors[$f] = '库存不能为负';
                else $patch[$f] = $n;
            } elseif ($f === 'cost') {
                // P0：供货价是分润/毛利基数，必填且必须 >0（0 会让基数失真）
                $n = round((float)$v, 2);
                if ($n <= 0) $errors[$f] = '请填写供货价（必须大于 0 元）';
                else $costPatch = $n;
            } else {
                $n = round((float)$v, 2);
                if ($n < 0) $errors[$f] = '售价不能为负';
                else $patch[$f] = $n;
            }
        }
        if ($errors) {
            throw new V6WriteException(400, 'PARAM_INVALID', '参数校验未通过：' . implode('；', array_values($errors)), ['errors' => $errors]);
        }
        // SKU 级补丁
        if (isset($payload['skus']) && is_array($payload['skus'])) {
            $byId = [];
            $byUnique = [];
            foreach ($skuRows as $r) {
                $byId[(int)$r['value_id']] = $r;
                $byUnique[(string)$r['unique']] = $r;
            }
            // 本次每个 SKU 的最终规格名称（未改则用库中原值），用于「同商品内不得重名」校验
            $finalSkuName = [];
            foreach ($skuRows as $r) $finalSkuName[(int)$r['value_id']] = (string)($r['sku'] ?? '');
            $skuNameTouched = false;
            // 行号 = 本次请求 skus[] 的顺序（1 起），与运营在规格表里看到的行号一致
            foreach (array_values($payload['skus']) as $idx => $item) {
                if (!is_array($item)) continue;
                $lineLabel = SkuNameService::rowLabel((int)$idx);
                $vid = (int)($item['value_id'] ?? 0);
                $uniq = (string)($item['unique'] ?? '');
                $row = $vid > 0 ? ($byId[$vid] ?? null) : ($uniq !== '' ? ($byUnique[$uniq] ?? null) : null);
                if (!$row) {
                    throw new V6WriteException(400, 'PARAM_INVALID', '规格不存在或不属于该商品', [
                        'field' => 'skus',
                        'value_id' => $vid,
                        'unique' => $uniq,
                    ]);
                }
                $p = [];
                foreach (['price', 'stock', 'cost'] as $f) {
                    if (!array_key_exists($f, $item)) continue;
                    if (!is_numeric($item[$f])) {
                        throw new V6WriteException(400, 'PARAM_INVALID', '规格「' . (string)($row['sku'] ?? '') . '」的 '
                            . ($f === 'cost' ? '供货价' : $f) . ' 必须是数字', ['field' => 'skus.' . $f]);
                    }
                    if ($f === 'cost') {
                        $c = round((float)$item[$f], 2);
                        if ($c <= 0) {
                            throw new V6WriteException(400, 'PARAM_INVALID', '规格「' . (string)($row['sku'] ?? '')
                                . '」请填写供货价（必须大于 0 元）', ['field' => 'skus.cost']);
                        }
                        $skuCostPatch[(int)$row['value_id']] = $c;
                        continue;
                    }
                    $p[$f] = $f === 'stock' ? (int)$item[$f] : round((float)$item[$f], 2);
                }
                // ---------- 规格名称 / 售卖单位 / 包装规格（每个规格自己的三列）----------
                $rowVid = (int)$row['value_id'];
                $rowLabel = (string)($row['sku'] ?? '') !== '' ? '「' . (string)$row['sku'] . '」' : 'value_id ' . $rowVid;
                if (array_key_exists('sku', $item)) {
                    // 2026-12-23 B1：规格名放开自由命名（中文/英文/数字/斜杠/空格…），只挡空名、
                    // 控制字符、逗号分隔符与超长；重名在下面统一按「第 N 行」指认。
                    $nameRaw = $item['sku'];
                    if (is_array($nameRaw) || is_object($nameRaw)) $nameRaw = '';
                    $nameIn = trim((string)$nameRaw);
                    $bad = SkuNameService::problem($nameIn);
                    if ($bad !== null) {
                        throw new V6WriteException(400, 'SKU_NAME_INVALID',
                            SkuNameService::message($bad, '规格' . $rowLabel),
                            ['field' => 'skus.sku', 'value_id' => $rowVid]);
                    }
                    $skuName = SkuNameService::clean($nameIn);
                    if ($skuName !== '') {
                        $p['sku'] = $skuName;
                        $finalSkuName[$rowVid] = $skuName;
                        $skuNameTouched = true;
                    }
                }
                if (array_key_exists('unit', $item)) {
                    // 局部保存：提交了这个键就必须有值；空/纯空白 → 400 并指明第几行（没提交该键 = 本次不改，不查库中存量）
                    $unitIn = SkuUnitService::clean($item['unit'], SkuUnitService::UNIT_MAX);
                    if ($unitIn === '') {
                        throw new V6WriteException(400, 'PARAM_INVALID', $lineLabel . '售卖单位不能为空',
                            ['field' => 'skus[' . $idx . '].unit', 'value_id' => $rowVid]);
                    }
                    if (SkuUnitService::tooLong($item['unit'], SkuUnitService::UNIT_MAX)) {
                        throw new V6WriteException(400, 'PARAM_INVALID', '售卖单位不能超过 ' . SkuUnitService::UNIT_MAX
                            . ' 个字符（' . $rowLabel . '）', ['field' => 'skus.unit', 'value_id' => $rowVid]);
                    }
                    if ($unitColsReady) {
                        $p['unit'] = $unitIn;
                    }
                }
                if (array_key_exists('box_spec', $item)) {
                    // 包装规格必填：提交了空串/纯空白 → 拒绝本次保存，不允许借空值把库里的值回退或清空
                    $boxIn = SkuUnitService::clean($item['box_spec'], SkuUnitService::BOX_SPEC_MAX);
                    if ($boxIn === '') {
                        throw new V6WriteException(400, 'PARAM_INVALID', $lineLabel . '包装规格不能为空',
                            ['field' => 'skus[' . $idx . '].box_spec', 'value_id' => $rowVid]);
                    }
                    if (SkuUnitService::tooLong($item['box_spec'], SkuUnitService::BOX_SPEC_MAX)) {
                        throw new V6WriteException(400, 'PARAM_INVALID', '包装规格不能超过 ' . SkuUnitService::BOX_SPEC_MAX
                            . ' 个字符（' . $rowLabel . '）', ['field' => 'skus.box_spec', 'value_id' => $rowVid]);
                    }
                    if ($unitColsReady) {
                        $p['box_spec'] = $boxIn;
                    }
                }
                // 净重（kg，选填）：整件净重，供买家端净含量 / 折合斤价展示；空 = 0；负数 / 非数字拦下
                if (array_key_exists('weight', $item)) {
                    $wv = $item['weight'];
                    if ($wv === null || $wv === '' || $wv === 0 || $wv === '0') {
                        $p['weight'] = 0.0;
                    } elseif (!is_numeric($wv)) {
                        throw new V6WriteException(400, 'PARAM_INVALID', $lineLabel . '净重必须是数字',
                            ['field' => 'skus[' . $idx . '].weight', 'value_id' => $rowVid]);
                    } else {
                        $wn = round((float)$wv, 2);
                        if ($wn < 0) {
                            throw new V6WriteException(400, 'PARAM_INVALID', $lineLabel . '净重不能为负',
                                ['field' => 'skus[' . $idx . '].weight', 'value_id' => $rowVid]);
                        }
                        if ($wn > 999999.99) {
                            throw new V6WriteException(400, 'PARAM_INVALID', $lineLabel . '净重数值过大',
                                ['field' => 'skus[' . $idx . '].weight', 'value_id' => $rowVid]);
                        }
                        $p['weight'] = $wn;
                    }
                }
                if ($p) $skuPatch[$rowVid] = $p;
            }
            // 同商品内规格名称不得重名：C 端「规格值串 → SKU」就是按这个串匹配的，
            // 重名会让买家点规格时选到另一条，必须 fail-closed 并指明冲突行。
            // 只在本次真的改了规格名称时校验 —— 纯改价/改库存的请求不该被历史数据卡住。
            if ($skuNameTouched) {
                $nameGroups = [];
                $vidRow = [];
                foreach ($skuRows as $ri => $r) $vidRow[(int)$r['value_id']] = $ri;
                foreach ($finalSkuName as $vidKey => $nm) {
                    if ($nm === '') continue;
                    $nameGroups[$nm][] = $vidRow[(int)$vidKey] ?? (int)$vidKey;
                }
                $dups = [];
                foreach ($nameGroups as $nm => $rowsIdx) {
                    if (count($rowsIdx) > 1) $dups[] = [(string)$nm, array_values($rowsIdx)];
                }
                if ($dups) {
                    throw new V6WriteException(400, 'SKU_NAME_DUPLICATE',
                        '规格名不能重复：' . SkuNameService::duplicateMessage($dups),
                        ['field' => 'skus.sku', 'conflicts' => array_map(static fn($d) => [
                            'sku' => $d[0],
                            'rows' => array_map(static fn($i) => SkuNameService::rowLabel((int)$i), $d[1]),
                        ], $dups)]);
                }
            }
        }
        if (!$patch && !$skuPatch && $costPatch === null && !$skuCostPatch) {
            throw new V6WriteException(400, 'PARAM_INVALID', '没有可保存的字段（当前状态只允许改价格/库存/成本/规格名称/售卖单位/包装规格/净重）', [
                'field' => 'body',
                'allowed' => array_merge(self::SKU_PATCH_FIELDS, ['skus', 'tiers']),
            ]);
        }
        if (!$skuPatch && count($visible) > 1 && $specType === 1) {
            throw new V6WriteException(400, 'SKU_REQUIRED', '多规格商品请按规格分别提交价格/库存（skus[]）', ['field' => 'skus']);
        }
        // 多规格供货价：禁止用「商品级 cost」含糊覆盖所有规格（会导致主表与 SKU 供货价不一致、分润基数错位）
        if ($specType === 1 && count($visible) > 1 && $costPatch !== null && !$skuCostPatch) {
            throw new V6WriteException(400, 'SKU_REQUIRED', '多规格商品请按规格分别提交供货价（skus[]）', ['field' => 'skus']);
        }
        // 单规格：商品级改动同步到唯一可见 SKU
        if (!$skuPatch && count($visible) === 1) {
            $one = $visible[0];
            $p = [];
            foreach (['price', 'stock', 'cost'] as $f) {
                if (array_key_exists($f, $patch)) $p[$f] = $patch[$f];
            }
            if ($p) $skuPatch[(int)$one['value_id']] = $p;
        }
        if ($costPatch !== null && count($visible) === 1) {
            $skuCostPatch[(int)$visible[0]['value_id']] = $costPatch;
        }
        // 基线：判断供货价是否真的变了（改价请求常常把整行 skus 一起带上，值没变就不能算「修改供货价」）
        $oldSkuCost = [];
        foreach ($skuRows as $r) {
            $oldSkuCost[(int)$r['value_id']] = round((float)$r['cost'], 2);
        }
        $oldProductCost = round((float)($before['product']['cost'] ?? 0), 2);
        $costChanged = false;
        foreach ($skuCostPatch as $vid => $c) {
            if (!isset($oldSkuCost[$vid]) || abs($c - $oldSkuCost[$vid]) > 0.0001) {
                $costChanged = true;
                break;
            }
        }
        if (!$costChanged && $costPatch !== null && abs($costPatch - $oldProductCost) > 0.0001) {
            $costChanged = true;
        }
        // G5（2026-12-20 定稿）：改供货价与改售价同权 = product.price.edit（店主默认全量可授予码）。
        // 只对「真的改了供货价」判权；只看不改为不判（避免影响只改售价的常用路径）。
        if ($costChanged) {
            $this->assertCostPerm($ctx, $identity);
        }
        // G8（2026-12-20 定稿）：**不论是否在售**，只要有「对外生效的已审核版本」（在售 or audit_status=3）
        // 改供货价一律进待审；草稿/待审/驳回且未上架 → 直写（随提交审核一起审，不做双重审核）。
        $auditRequired = ProductAuditConfig::required();
        $pendingSupported = ProductMaterialPendingService::supported();
        // 2026-12-27：资料变更不再进待审区；只要已有生效版本（已通过 / 在售 / 供货价待审中）改供货价就继续进待审，
        // 避免「待审期间再改一次」或「已下架商品」绕过审核。
        $pendingNow = ProductMaterialPendingService::load($pid);
        $pendingOnlyCost = !empty($pendingNow)
            && !array_diff(array_keys($pendingNow), [ProductMaterialPendingService::COST_KEY, ProductMaterialPendingService::SKU_COST_KEY]);
        $costReviewRequired = (int)($before['audit_status'] ?? 0) === self::AUDIT_APPROVED
            || (int)($before['product']['is_show'] ?? 0) === 1
            || $pendingOnlyCost;
        $useCostPending = $costChanged
            && $auditRequired
            && $costReviewRequired
            && $pendingSupported;
        // G3（2026-12-20 定稿）：审核开关关闭 = 仍必填（cost>0 仍校验），但**不生成 pending**、直写生效；
        // 回执 cost_pending=0 + cost_pending_reason 说明原因（前端据此说「已生效」，不谎称"已提交审核"）。
        $costPendingReason = '';
        if ($costChanged && !$useCostPending) {
            $costPendingReason = !$auditRequired
                ? 'audit_disabled'
                : (!$pendingSupported ? 'pending_not_supported' : 'no_effective_version');
        }
        // 未走审核（免审核开关 / 尚无生效版本 / DDL 未上）→ 沿用旧行为：即时写主表与 SKU
        if (!$useCostPending) {
            if ($costPatch !== null) {
                $patch['cost'] = $costPatch;
            }
            foreach ($skuCostPatch as $vid => $c) {
                $skuPatch[$vid] = array_merge($skuPatch[$vid] ?? [], ['cost' => $c]);
            }
        }
        // G6 新增口径：缺供货价的历史商品允许只改售价/库存 —— 不回 400，也不填 0，只在回执提示补录
        $missingCostNow = round((float)($before['product']['cost'] ?? 0), 2) <= 0;

        $now = V6WriteSupport::now();
        // 待审区的 SKU 供货价按「SKU 展示串」存（PC/小程序两条链都能稳定给出；'' = 单规格），
        // 审核闸门 costOverride 与 apply() 都按同一 key 对齐（unique/value_id 作兼容兜底）。
        $skuCostPayload = [];
        if ($useCostPending && $skuCostPatch) {
            $skuById = [];
            foreach ($skuRows as $r) {
                $skuById[(int)$r['value_id']] = (string)$r['sku'];
            }
            foreach ($skuCostPatch as $vid => $c) {
                $k = $skuById[(int)$vid] ?? '';
                $skuCostPayload[$k] = $c;
            }
        }
        $costPendingPayload = $useCostPending
            ? ProductMaterialPendingService::normalizeCostPayload($costPatch, $skuCostPayload)
            : [];
        $out = Db::transaction(function () use ($pid, $merId, $adminId, $operator, $patch, $skuPatch, $before, $now, $identity, $useCostPending, $costPendingPayload, $costPatch, $skuCostPatch, $costPendingReason, $missingCostNow, $unitColsReady) {
            if ($patch) {
                Db::name('store_product')->where('product_id', $pid)->where('mer_id', $merId)->update($patch);
            }
            foreach ($skuPatch as $vid => $p) {
                Db::name('store_product_attr_value')->where('product_id', $pid)->where('value_id', $vid)->update($p);
            }
            // 不许假成功：规格名称/售卖单位/包装规格写后逐条回读（这三列运营要能「存得住、看得见」）
            $skuTextMismatch = [];
            foreach ($skuPatch as $vid => $p) {
                $want = [];
                foreach (['sku', 'unit', 'box_spec'] as $f) {
                    if (array_key_exists($f, $p)) $want[$f] = (string)$p[$f];
                }
                if (!$want) continue;
                $got = Db::name('store_product_attr_value')->where('product_id', $pid)->where('value_id', $vid)
                    ->field('sku,weight' . ($unitColsReady ? ',unit,box_spec' : ''))->find() ?: [];
                foreach ($want as $f => $v) {
                    if ((string)($got[$f] ?? '') !== $v) {
                        $skuTextMismatch['value_id ' . $vid . '.' . $f] = ['want' => $v, 'actual' => (string)($got[$f] ?? '')];
                    }
                }
                if (array_key_exists('weight', $p) && abs((float)($got['weight'] ?? 0) - (float)$p['weight']) > 0.0001) {
                    $skuTextMismatch['value_id ' . $vid . '.weight'] = ['want' => (float)$p['weight'], 'actual' => (float)($got['weight'] ?? 0)];
                }
            }
            if ($skuTextMismatch) {
                throw new V6WriteException(500, 'READBACK_MISMATCH', '保存后回读不一致，已回滚，请联系平台', ['mismatch' => $skuTextMismatch]);
            }
            // 供货价待审：只进待审区，主表/SKU 保持旧值 → 审核期间分润/毛利仍按旧值计算
            if ($useCostPending) {
                if (!$costPendingPayload) {
                    throw new V6WriteException(400, 'COST_INVALID', '请填写供货价（必须大于 0 元）', ['field' => 'cost']);
                }
                ProductMaterialPendingService::lock($pid);
                ProductMaterialPendingService::merge($pid, $costPendingPayload);
                $extPatch = [
                    'audit_status' => self::AUDIT_PENDING,
                    'submit_time' => $now,
                    'reject_reason' => '',
                    'update_time' => $now,
                ];
                $hasExt = Db::name('meishida_product_ext')->where('product_id', $pid)->find();
                if ($hasExt) {
                    Db::name('meishida_product_ext')->where('product_id', $pid)->update($extPatch);
                } else {
                    Db::name('meishida_product_ext')->insert(array_merge($extPatch, ['product_id' => $pid]));
                }
            }
            // 多规格且本次按 SKU 改了价：回算主表「最低售价」= 可见 SKU 最低价（否则主表/SPU/SKU 三处不一致）。
            // 仅传商品级 price（未传 skus）时保持旧行为，不在这里改写，避免与商户明确输入冲突。
            $skuPriceChanged = false;
            foreach ($skuPatch as $p) {
                if (array_key_exists('price', $p)) { $skuPriceChanged = true; break; }
            }
            if ($skuPriceChanged) $this->recountMinPrice($pid);
            // C 端列表/搜索真源在 eb_store_spu（S.price/S.store_name/S.ot_price）：改价/改库存后必须回刷，
            // 否则出现「列表旧价、详情新价」。失败只记日志、不回滚本单主表（与 M1 apply 同口径）。
            $spuSynced = app()->make(SpuSyncService::class)->safeSync($pid, $merId);
            $read = $this->readBack($merId, $pid);
            // 回读校验：请求里的每个字段都必须真的落库
            $mismatch = [];
            foreach ($patch as $k => $v) {
                $actual = is_float($v) ? round((float)($read['product'][$k] ?? 0), 2) : (int)($read['product'][$k] ?? 0);
                if (is_float($v) ? abs($actual - $v) > 0.0001 : $actual !== $v) {
                    $mismatch[$k] = ['want' => $v, 'actual' => $actual];
                }
            }
            if ($mismatch) {
                throw new V6WriteException(500, 'READBACK_MISMATCH', '保存后回读不一致，已回滚，请联系平台', ['mismatch' => $mismatch]);
            }

            V6WriteSupport::audit(
                'product.merchant.price_update',
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($read['product']['bar_code'] ?? '')],
                    'before' => [
                        'price' => (float)($before['product']['price'] ?? 0),
                        'cost' => (float)($before['product']['cost'] ?? 0),
                        'stock' => (int)($before['product']['stock'] ?? 0),
                    ],
                    'after' => [
                        'price' => (float)($read['product']['price'] ?? 0),
                        'cost' => (float)($read['product']['cost'] ?? 0),
                        'cost@pending' => $useCostPending ? ($costPendingPayload[ProductMaterialPendingService::COST_KEY] ?? null) : null,
                        'sku_cost@pending' => $useCostPending ? ($costPendingPayload[ProductMaterialPendingService::SKU_COST_KEY] ?? null) : null,
                        'stock' => (int)($read['product']['stock'] ?? 0),
                        'sku_patched' => count($skuPatch),
                        'spu_synced' => $spuSynced ? 1 : 0,
                    ],
                    'merchant_id' => $merId,
                    'remark' => ($useCostPending
                            ? '商户改价/改库存 + 提交供货价审核（'
                            : '商户改价/改库存（')
                        . V6WriteSupport::cut((string)($read['product']['store_name'] ?? ''), 40) . '）'
                        . $this->identityRemark($identity),
                ],
                array_merge(V6WriteSupport::requestMeta(), ['operator' => $operator, 'source' => 'merchant']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'update'],
                true
            );

            return [
                'product_id' => $pid,
                'mer_id' => $merId,
                'audit_status' => (int)$read['audit_status'],
                'audit_status_text' => self::AUDIT_STATUS_TEXT[(int)$read['audit_status']] ?? '',
                'is_show' => (int)($read['product']['is_show'] ?? 0),
                'message' => $useCostPending
                    ? '售价/库存已生效；供货价已提交平台审核，审核期间仍按原供货价结算'
                    : '已保存（当前状态只改价格/库存，不触发重新审核）',
                // P0 供货价审核：让前端能明确区分「已生效 / 待审核」，不假成功
                'cost_pending' => $useCostPending ? 1 : 0,
                'cost_pending_hint' => $useCostPending ? '供货价修改需平台审核，审核期间按原供货价结算' : '',
                'cost_pending_reason' => $costPendingReason,
                // 前端 parseCostAuditAck 读 ack.payload.audit（与 /save 通道同形），这里给一份等价块
                'audit' => [
                    'cost_pending' => $useCostPending ? 1 : 0,
                    'cost_pending_hint' => $useCostPending ? '供货价修改需平台审核，审核期间按原供货价结算' : '',
                    'cost_pending_reason' => $costPendingReason,
                    'pending_fields' => $useCostPending ? array_keys(ProductMaterialPendingService::load($pid)) : [],
                    'kept_online' => (int)($read['product']['is_show'] ?? 0) === 1 ? 1 : 0,
                    'message' => $useCostPending
                        ? '供货价已提交平台审核；审核期间仍按原供货价结算'
                        : '已保存（当前状态不需要平台审核）',
                ],
                'pending_cost' => $useCostPending ? ProductMaterialPendingService::pendingCostOf($pid) : null,
                'price_stock_applied' => ($patch || $skuPatch) ? 1 : 0,
                'pending_fields' => $useCostPending ? array_keys(ProductMaterialPendingService::load($pid)) : [],
                // G6：缺供货价提示（不阻断保存，只提醒补录；补录会进平台审核）
                'missing_cost' => $missingCostNow ? 1 : 0,
                'missing_cost_hint' => $missingCostNow ? '该商品缺供货价，请补录（补录将进入平台审核）' : '',
                'product' => $read['product'],
                'sku_count' => (int)$read['sku_count'],
                'tier_count' => (int)$read['tier_count'],
                'spu_synced' => $spuSynced ? 1 : 0,
                'operator' => $this->operatorOut($operator, $identity),
                'readback' => 1,
            ];
        });

        return $out;
    }

    // ==================================================================
    // 在售/待审商品：规格结构变更（增行 / 删行 / 改规格名）
    // ==================================================================

    /** 规格结构上限（与前端 ROW_MAX 一致） */
    const SKU_STRUCTURE_MAX = 20;

    /** 规格结构是否变化：新增行 / 删行 / 规格名或规格值变化 */
    private function isSkuStructureChange(array $skus, array $skuRows): bool
    {
        $byId = [];
        $byUnique = [];
        foreach ($skuRows as $r) {
            $byId[(int)$r['value_id']] = $r;
            if ((string)$r['unique'] !== '') $byUnique[(string)$r['unique']] = $r;
        }
        $seen = [];
        foreach (array_values($skus) as $item) {
            if (!is_array($item)) return false;
            $vid = (int)($item['value_id'] ?? 0);
            $uniq = trim((string)($item['unique'] ?? ''));
            $row = $vid > 0 ? ($byId[$vid] ?? null) : ($uniq !== '' ? ($byUnique[$uniq] ?? null) : null);
            if (!$row) return true;
            $rowVid = (int)$row['value_id'];
            if (isset($seen[$rowVid])) return true;
            $seen[$rowVid] = true;
            if (array_key_exists('detail', $item)) {
                $newCombo = SkuNameService::comboKey($item['detail']);
                $oldCombo = SkuNameService::comboKey($row['detail'] ?? '');
                if ($newCombo !== '' && $newCombo !== $oldCombo) return true;
            }
            if (array_key_exists('sku', $item)) {
                $newName = SkuNameService::clean($item['sku']);
                if ($newName !== '' && $newName !== (string)($row['sku'] ?? '')) return true;
            }
        }
        return count($seen) !== count($skuRows);
    }

    /**
     * 待审/已通过商品：规格结构变更（增行 / 删行 / 改规格名），保存即生效（供货价仍走待审）。
     * 入参 skus[] = 完整的新规格表（一行一规格）：
     *   · 带 value_id / unique 的行 = 修改已有 SKU（沿用原 unique，历史订单/购物车身份不断）；
     *   · 不带 value_id / unique 的行 = 新增 SKU（按规格组合键生成 unique）；
     *   · 库里有但本次没提交的行 = 删除该 SKU（硬删，与全量编辑 clearAttr 同口径）。
     * 同步维护：eb_store_product_attr（规格选项）、store_product.spec_type / 最低售价 / 总库存 / 供货价 / unit_name、SPU。
     */
    private function patchSkuStructure(array $payload, array $before, int $merId, int $adminId, array $operator, array $identity, array $skuRows, bool $unitColsReady, array $ctx = []): array
    {
        $pid = (int)$before['product']['product_id'];
        $oldProduct = (array)$before['product'];
        $submittedRaw = array_values((array)$payload['skus']);
        if (count($submittedRaw) < 1) {
            throw new V6WriteException(400, 'PARAM_INVALID', '至少保留 1 行规格', ['field' => 'skus']);
        }
        if (count($submittedRaw) > self::SKU_STRUCTURE_MAX) {
            throw new V6WriteException(400, 'PARAM_INVALID', '规格最多 ' . self::SKU_STRUCTURE_MAX . ' 行', ['field' => 'skus', 'max' => self::SKU_STRUCTURE_MAX]);
        }

        $byId = [];
        $byUnique = [];
        foreach ($skuRows as $r) {
            $byId[(int)$r['value_id']] = $r;
            if ((string)$r['unique'] !== '') $byUnique[(string)$r['unique']] = $r;
            $decoded = json_decode((string)($r['detail'] ?? ''), true);
            if (is_array($decoded) && count($decoded) > 1) {
                throw new V6WriteException(400, 'SPEC_STRUCTURE_UNSUPPORTED',
                    '该商品是多维度组合规格，暂不支持在在售商品上增删规格行；如需调整请联系平台',
                    ['field' => 'skus', 'value_id' => (int)$r['value_id']]);
            }
        }

        $defaultUnit = (string)($oldProduct['unit_name'] ?? '') !== '' ? (string)$oldProduct['unit_name'] : '件';
        $defaultBox = (string)($before['ext']['box_spec'] ?? '');
        $rows = [];
        $seenVid = [];
        foreach ($submittedRaw as $idx => $item) {
            if (!is_array($item)) $item = [];
            $line = SkuNameService::rowLabel((int)$idx);
            $vid = (int)($item['value_id'] ?? 0);
            $uniq = trim((string)($item['unique'] ?? ''));
            $old = $vid > 0 ? ($byId[$vid] ?? null) : ($uniq !== '' ? ($byUnique[$uniq] ?? null) : null);
            if ($old) {
                $ov = (int)$old['value_id'];
                if (isset($seenVid[$ov])) {
                    throw new V6WriteException(400, 'PARAM_INVALID', $line . '重复提交了同一规格', ['field' => 'skus', 'value_id' => $ov]);
                }
                $seenVid[$ov] = true;
            }

            $hasNameKey = array_key_exists('sku', $item);
            $hasDetailKey = array_key_exists('detail', $item);
            $nameRaw = '';
            if ($hasNameKey) {
                $nv = $item['sku'];
                $nameRaw = is_scalar($nv) ? trim((string)$nv) : '';
            }
            $detailParts = [];
            if ($hasDetailKey) {
                $dv = $item['detail'];
                if (is_array($dv)) {
                    foreach ($dv as $one) {
                        $one = is_scalar($one) ? trim((string)$one) : '';
                        if ($one !== '') $detailParts[] = $one;
                    }
                } elseif (is_scalar($dv) && trim((string)$dv) !== '') {
                    $detailParts[] = trim((string)$dv);
                }
            }
            if (count($detailParts) > 1) {
                throw new V6WriteException(400, 'SPEC_STRUCTURE_UNSUPPORTED', $line . '是多维度组合规格，暂不支持直接修改', ['field' => 'skus[' . $idx . '].detail']);
            }

            if (!$old && !$hasNameKey && !$hasDetailKey) {
                throw new V6WriteException(400, 'SKU_NAME_INVALID', SkuNameService::message(SkuNameService::CODE_BLANK, $line), ['field' => 'skus[' . $idx . '].sku']);
            }
            if ($hasNameKey && $nameRaw !== '') {
                $bad = SkuNameService::problem($nameRaw);
                if ($bad !== null) {
                    throw new V6WriteException(400, 'SKU_NAME_INVALID', SkuNameService::message($bad, $line), ['field' => 'skus[' . $idx . '].sku']);
                }
                $name = SkuNameService::clean($nameRaw);
            } elseif ($hasDetailKey) {
                $name = (string)($detailParts[0] ?? '');
                if ($name !== '') {
                    $bad = SkuNameService::problem($name);
                    if ($bad !== null) {
                        throw new V6WriteException(400, 'SKU_NAME_INVALID', SkuNameService::message($bad, $line), ['field' => 'skus[' . $idx . '].detail']);
                    }
                    $name = SkuNameService::clean($name);
                }
            } else {
                $name = (string)($old['sku'] ?? '');
            }

            $oldPrice = $old ? round((float)$old['price'], 2) : null;
            $oldStock = $old ? (int)$old['stock'] : null;
            $oldCost = $old ? round((float)$old['cost'], 2) : null;
            $oldUnit = $old && $unitColsReady ? (string)($old['unit'] ?? '') : '';
            if ($oldUnit === '') $oldUnit = $defaultUnit;
            $oldBox = $old && $unitColsReady ? (string)($old['box_spec'] ?? '') : '';
            if ($oldBox === '') $oldBox = $defaultBox;
            $oldWeight = $old ? (float)($old['weight'] ?? 0) : 0.0;

            $priceIn = array_key_exists('price', $item) ? $item['price'] : null;
            if ($priceIn === null && $oldPrice === null) {
                throw new V6WriteException(400, 'PARAM_INVALID', $line . '售价不能为空', ['field' => 'skus[' . $idx . '].price']);
            }
            if ($priceIn !== null && (!is_numeric($priceIn) || round((float)$priceIn, 2) <= 0)) {
                throw new V6WriteException(400, 'PARAM_INVALID', $line . '售价必须大于 0', ['field' => 'skus[' . $idx . '].price']);
            }
            $price = $priceIn !== null ? round((float)$priceIn, 2) : (float)$oldPrice;

            $stockIn = array_key_exists('stock', $item) ? $item['stock'] : null;
            if ($stockIn === null && $oldStock === null) {
                throw new V6WriteException(400, 'PARAM_INVALID', $line . '库存不能为空', ['field' => 'skus[' . $idx . '].stock']);
            }
            if ($stockIn !== null) {
                $sn = is_numeric($stockIn) ? (float)$stockIn : -1;
                if ($sn < 0 || floor($sn) != $sn) {
                    throw new V6WriteException(400, 'PARAM_INVALID', $line . '库存必须是不小于 0 的整数', ['field' => 'skus[' . $idx . '].stock']);
                }
            }
            $stock = $stockIn !== null ? (int)$stockIn : (int)$oldStock;

            $costIn = array_key_exists('cost', $item) ? $item['cost'] : null;
            if ($costIn === null && $oldCost === null) {
                throw new V6WriteException(400, 'PARAM_INVALID', $line . '请填写供货价（必须大于 0 元）', ['field' => 'skus[' . $idx . '].cost']);
            }
            if ($costIn !== null && (!is_numeric($costIn) || round((float)$costIn, 2) <= 0)) {
                throw new V6WriteException(400, 'PARAM_INVALID', $line . '请填写供货价（必须大于 0 元）', ['field' => 'skus[' . $idx . '].cost']);
            }
            $costNew = $costIn !== null ? round((float)$costIn, 2) : (float)$oldCost;

            $unit = $oldUnit;
            if (array_key_exists('unit', $item)) {
                $unitIn = SkuUnitService::clean($item['unit'], SkuUnitService::UNIT_MAX);
                if ($unitIn === '') {
                    throw new V6WriteException(400, 'PARAM_INVALID', $line . '售卖单位不能为空', ['field' => 'skus[' . $idx . '].unit']);
                }
                if (SkuUnitService::tooLong($item['unit'], SkuUnitService::UNIT_MAX)) {
                    throw new V6WriteException(400, 'PARAM_INVALID', '售卖单位不能超过 ' . SkuUnitService::UNIT_MAX . ' 个字符（' . $line . '）', ['field' => 'skus[' . $idx . '].unit']);
                }
                $unit = $unitIn;
            } elseif (!$old) {
                throw new V6WriteException(400, 'PARAM_INVALID', $line . '售卖单位不能为空', ['field' => 'skus[' . $idx . '].unit']);
            }
            $box = $oldBox;
            if (array_key_exists('box_spec', $item)) {
                $boxIn = SkuUnitService::clean($item['box_spec'], SkuUnitService::BOX_SPEC_MAX);
                if ($boxIn === '') {
                    throw new V6WriteException(400, 'PARAM_INVALID', $line . '包装规格不能为空', ['field' => 'skus[' . $idx . '].box_spec']);
                }
                if (SkuUnitService::tooLong($item['box_spec'], SkuUnitService::BOX_SPEC_MAX)) {
                    throw new V6WriteException(400, 'PARAM_INVALID', '包装规格不能超过 ' . SkuUnitService::BOX_SPEC_MAX . ' 个字符（' . $line . '）', ['field' => 'skus[' . $idx . '].box_spec']);
                }
                $box = $boxIn;
            } elseif (!$old) {
                throw new V6WriteException(400, 'PARAM_INVALID', $line . '包装规格不能为空', ['field' => 'skus[' . $idx . '].box_spec']);
            }
            $weight = $oldWeight;
            if (array_key_exists('weight', $item)) {
                $wv = $item['weight'];
                if ($wv === null || $wv === '' || $wv === 0 || $wv === '0') {
                    $weight = 0.0;
                } elseif (is_numeric($wv) && (float)$wv >= 0) {
                    $weight = round((float)$wv, 2);
                }
            }

            $rows[] = [
                'value_id' => $old ? (int)$old['value_id'] : 0,
                'name' => $name,
                'price' => $price,
                'stock' => $stock,
                'cost_new' => $costNew,
                'cost_old' => $oldCost,
                'cost_db' => $costNew,
                'unit' => $unit,
                'box_spec' => $box,
                'weight' => $weight,
            ];
        }

        $rowCount = count($rows);
        $names = array_map(static fn($r) => (string)$r['name'], $rows);
        $hasAnyName = false;
        foreach ($names as $n) {
            if ($n !== '') {
                $hasAnyName = true;
                break;
            }
        }
        $specType = ($rowCount > 1 || $hasAnyName) ? 1 : 0;
        if ($specType === 1) {
            foreach ($rows as $i => $r) {
                if ($r['name'] === '') {
                    throw new V6WriteException(400, 'SKU_NAME_INVALID',
                        SkuNameService::message(SkuNameService::CODE_BLANK, SkuNameService::rowLabel((int)$i)),
                        ['field' => 'skus[' . $i . '].sku']);
                }
            }
            $dups = SkuNameService::duplicates($names);
            if ($dups) {
                $conflicts = [];
                foreach ($dups as $dup) {
                    [$nm, $idxList] = $dup;
                    $conflicts[] = ['sku' => (string)$nm, 'rows' => array_map(static fn($i) => SkuNameService::rowLabel((int)$i), $idxList)];
                }
                throw new V6WriteException(400, 'SKU_NAME_DUPLICATE',
                    '规格名不能重复：' . SkuNameService::duplicateMessage($dups),
                    ['field' => 'skus.sku', 'conflicts' => $conflicts]);
            }
        }

        // 供货价：在售/已通过/供货价待审中 → 新供货价进待审区（分润基数审核期间按旧值）
        $auditRequired = ProductAuditConfig::required();
        $pendingSupported = ProductMaterialPendingService::supported();
        $pendingNow = ProductMaterialPendingService::load($pid);
        $pendingOnlyCost = !empty($pendingNow)
            && !array_diff(array_keys($pendingNow), [ProductMaterialPendingService::COST_KEY, ProductMaterialPendingService::SKU_COST_KEY]);
        $costReviewRequired = (int)($before['audit_status'] ?? 0) === self::AUDIT_APPROVED
            || (int)($oldProduct['is_show'] ?? 0) === 1
            || $pendingOnlyCost;
        $useCostPending = $auditRequired && $pendingSupported && $costReviewRequired;

        $oldProductCost = round((float)($oldProduct['cost'] ?? 0), 2);
        $minOldCost = null;
        foreach ($skuRows as $r) {
            $c = round((float)($r['cost'] ?? 0), 2);
            if ($c > 0 && ($minOldCost === null || $c < $minOldCost)) $minOldCost = $c;
        }
        $fallbackOldCost = $oldProductCost > 0 ? $oldProductCost : ($minOldCost ?? 0);

        $costChanged = false;
        $pendingSkuCosts = [];
        foreach ($rows as &$r) {
            $isNew = (int)$r['value_id'] <= 0;
            if ($isNew) {
                $costChanged = true;
                if ($useCostPending) {
                    $pendingSkuCosts[$r['name']] = $r['cost_new'];
                    // 2026-12-27 评审修复：审核期间新规格沿用旧供货价；旧供货价为 0 时写 0，不得把新供货价直接落库生效
                    $r['cost_db'] = $fallbackOldCost > 0 ? $fallbackOldCost : 0.0;
                }
            } elseif (abs((float)$r['cost_new'] - (float)$r['cost_old']) > 0.0001) {
                $costChanged = true;
                if ($useCostPending) {
                    $pendingSkuCosts[$r['name']] = $r['cost_new'];
                    $r['cost_db'] = (float)$r['cost_old'];
                }
            }
        }
        unset($r);

        if ($costChanged) {
            $this->assertCostPerm($ctx, $identity);
        }
        $costPendingOn = $useCostPending && $costChanged;
        $costPendingPayload = $costPendingOn
            ? ProductMaterialPendingService::normalizeCostPayload(
                ($specType === 0 && isset($pendingSkuCosts[''])) ? $pendingSkuCosts[''] : null,
                $pendingSkuCosts
            )
            : [];
        $costPendingReason = '';
        if ($costChanged && !$useCostPending) {
            $costPendingReason = !$auditRequired
                ? 'audit_disabled'
                : (!$pendingSupported ? 'pending_not_supported' : 'no_effective_version');
        }

        $now = V6WriteSupport::now();
        $beforeSnapshot = [
            'spec_type' => (int)($oldProduct['spec_type'] ?? 0),
            'sku_count' => count($skuRows),
            'price' => (float)($oldProduct['price'] ?? 0),
            'cost' => $oldProductCost,
            'stock' => (int)($oldProduct['stock'] ?? 0),
        ];
        $attrValuesWant = $specType === 1 ? implode(SkuNameService::ATTR_VALUE_SEP, array_values($names)) : '';

        $out = Db::transaction(function () use (
            $pid, $merId, $rows, $specType, $skuRows, $useCostPending, $costPendingOn, $costPendingPayload,
            $operator, $identity, $now, $unitColsReady, $names, $attrValuesWant, $beforeSnapshot, $auditRequired,
            $pendingSupported, $costPendingReason, $costChanged, $pendingOnlyCost
        ) {
            Db::name('store_product')->where('product_id', $pid)->lock(true)->find();

            // 1) 删除本次没提交的旧 SKU
            $keep = [];
            foreach ($rows as $r) {
                if ((int)$r['value_id'] > 0) $keep[] = (int)$r['value_id'];
            }
            $removeIds = [];
            foreach ($skuRows as $sr) {
                $sid = (int)$sr['value_id'];
                if (!in_array($sid, $keep, true)) $removeIds[] = $sid;
            }
            if ($removeIds) {
                Db::name('store_product_attr_value')->where('product_id', $pid)->whereIn('value_id', $removeIds)->delete();
            }

            // 2) 更新已有 / 新增（新行沿用历史 unique 生成规则：substr(md5(组合键.product_id), 12, 11) . '0'）
            $finalIds = [];
            foreach ($rows as $i => $r) {
                $detailJson = $r['name'] !== '' ? json_encode([$r['name']], JSON_UNESCAPED_UNICODE) : '[]';
                $base = [
                    'sku' => $r['name'],
                    'detail' => $detailJson,
                    'price' => $r['price'],
                    'cost' => $r['cost_db'],
                    'stock' => $r['stock'],
                    'weight' => $r['weight'],
                    'is_show' => 1,
                    'is_default_select' => $i === 0 ? 1 : 0,
                ];
                if ($unitColsReady) {
                    $base['unit'] = $r['unit'];
                    $base['box_spec'] = $r['box_spec'];
                }
                if ((int)$r['value_id'] > 0) {
                    Db::name('store_product_attr_value')->where('product_id', $pid)->where('value_id', (int)$r['value_id'])->update($base);
                    $finalIds[$i] = (int)$r['value_id'];
                } else {
                    $comboKey = $r['name'];
                    $unique = substr(md5($comboKey . $pid), 12, 11) . '0';
                    $exists = Db::name('store_product_attr_value')->where('product_id', $pid)->where('unique', $unique)->count();
                    if ($exists > 0) $unique = substr(md5($comboKey . $pid . '#' . $i . '#' . $now), 12, 11) . '0';
                    $ins = array_merge($base, [
                        'product_id' => $pid,
                        'unique' => $unique,
                        'ot_price' => $r['price'],
                        'image' => null,
                        'bar_code' => '',
                        'sales' => 0,
                    ]);
                    $finalIds[$i] = (int)Db::name('store_product_attr_value')->insertGetId($ins);
                }
            }

            // 3) 规格维度表与 spec_type 对齐
            $oldAttrName = (string)(Db::name('store_product_attr')->where('product_id', $pid)->value('attr_name') ?? '');
            Db::name('store_product_attr')->where('product_id', $pid)->delete();
            if ($specType === 1) {
                Db::name('store_product_attr')->insert([
                    'product_id' => $pid,
                    'attr_name' => $oldAttrName !== '' ? $oldAttrName : '箱规',
                    'attr_values' => $attrValuesWant,
                    'type' => 0,
                ]);
            }

            // 4) 主表汇总：最低售价 / 总库存 / 供货价（待审时不改）/ 售卖单位 / spec_type
            $prices = [];
            $costs = [];
            $stockSum = 0;
            foreach ($rows as $r) {
                $prices[] = (float)$r['price'];
                $costs[] = (float)$r['cost_db'];
                $stockSum += (int)$r['stock'];
            }
            $agg = [
                'spec_type' => $specType,
                'price' => $prices ? round(min($prices), 2) : 0,
                'stock' => $stockSum,
            ];
            $topUnit = (string)($rows[0]['unit'] ?? '');
            if ($unitColsReady && $topUnit !== '') $agg['unit_name'] = $topUnit;
            if (!($useCostPending && $costChanged)) {
                $validCosts = array_values(array_filter($costs, static fn($c) => $c > 0));
                if ($validCosts) $agg['cost'] = round(min($validCosts), 2);
            }
            Db::name('store_product')->where('product_id', $pid)->where('mer_id', $merId)->update($agg);

            // 5) 供货价待审：先剔除已删除/改名后不存在的 sku_cost 残留键，再合并本次新值；
            //    有待审新值 → 只进待审区并转待审（主表/SKU 仍保持旧供货价）。
            ProductMaterialPendingService::lock($pid);
            $extRow = Db::name('meishida_product_ext')->where('product_id', $pid)->find();
            $pendingCur = [];
            if ($extRow && is_string($extRow['pending_payload'] ?? null) && trim((string)$extRow['pending_payload']) !== '') {
                $decodedPending = json_decode((string)$extRow['pending_payload'], true);
                if (is_array($decodedPending)) $pendingCur = $decodedPending;
            }
            $keepNames = [];
            foreach ($rows as $r) {
                if ((string)$r['name'] !== '') $keepNames[(string)$r['name']] = true;
            }
            // 2026-12-27 评审修复：规格改名时待审供货价随 value_id 迁移到新规格名，不再被静默丢弃
            $renamePending = [];
            foreach ($rows as $r) {
                $vid = (int)$r['value_id'];
                if ($vid <= 0) continue;
                foreach ($skuRows as $sr) {
                    if ((int)$sr['value_id'] !== $vid) continue;
                    $oldName = (string)($sr['sku'] ?? '');
                    $newName = (string)$r['name'];
                    if ($oldName !== '' && $oldName !== $newName && !isset($keepNames[$oldName]) && $newName !== '') {
                        $renamePending[$oldName] = $newName;
                    }
                    break;
                }
            }
            if (!empty($pendingCur[ProductMaterialPendingService::SKU_COST_KEY]) && is_array($pendingCur[ProductMaterialPendingService::SKU_COST_KEY])) {
                $cleanPendingCost = [];
                foreach ($pendingCur[ProductMaterialPendingService::SKU_COST_KEY] as $pk => $pv) {
                    $pk = (string)$pk;
                    if (isset($keepNames[$pk])) {
                        $cleanPendingCost[$pk] = $pv;
                    } elseif (isset($renamePending[$pk]) && !isset($cleanPendingCost[$renamePending[$pk]])) {
                        $cleanPendingCost[$renamePending[$pk]] = $pv;
                    }
                }
                if ($cleanPendingCost) $pendingCur[ProductMaterialPendingService::SKU_COST_KEY] = $cleanPendingCost;
                else unset($pendingCur[ProductMaterialPendingService::SKU_COST_KEY]);
            }
            $mergedPending = array_merge($pendingCur, $costPendingPayload);
            if ($mergedPending) {
                $extPatch = [
                    'pending_payload' => json_encode($mergedPending, JSON_UNESCAPED_UNICODE),
                    'pending_time' => $now,
                    'update_time' => $now,
                ];
                if ($costPendingOn) {
                    $extPatch['audit_status'] = self::AUDIT_PENDING;
                    $extPatch['submit_time'] = $now;
                    $extPatch['reject_reason'] = '';
                }
                if ($extRow) {
                    Db::name('meishida_product_ext')->where('product_id', $pid)->update($extPatch);
                } else {
                    Db::name('meishida_product_ext')->insert(array_merge($extPatch, ['product_id' => $pid]));
                }
            } elseif ($extRow && (string)($extRow['pending_payload'] ?? '') !== '') {
                // 待审区被清空（如删掉了唯一带待审供货价的规格行）：只有「仅供货价待审」才回已通过
                $extPatch = ['pending_payload' => null, 'pending_time' => null, 'update_time' => $now];
                if ($pendingOnlyCost && (int)($extRow['audit_status'] ?? 0) === self::AUDIT_PENDING) {
                    $extPatch['audit_status'] = self::AUDIT_APPROVED;
                    $extPatch['reject_reason'] = '';
                    // 2026-12-27 评审修复：待审被清空并自动恢复「已通过」必须留审计可追溯
                    V6WriteSupport::audit(
                        'product.cost_pending.withdraw',
                        [
                            'target' => ['type' => 'product', 'id' => $pid, 'sn' => ''],
                            'before' => ['audit_status' => self::AUDIT_PENDING, 'pending_payload' => (string)($extRow['pending_payload'] ?? '')],
                            'after' => ['audit_status' => self::AUDIT_APPROVED, 'pending_payload' => ''],
                            'merchant_id' => $merId,
                            'remark' => '规格删减导致供货价待审项清空，撤回待审并恢复已通过',
                        ],
                        array_merge(V6WriteSupport::requestMeta(), ['operator' => $operator, 'source' => 'merchant']),
                        ['domain' => 'product', 'module' => 'product', 'action' => 'cost_withdraw'],
                        true
                    );
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update($extPatch);
            }

            // 6) 回读校验（每行逐字段比对 + 主表 spec_type / 规格选项）
            $dbRows = Db::name('store_product_attr_value')->where('product_id', $pid)
                ->field('value_id,sku,unique,detail,price,cost,stock,weight,is_show' . ($unitColsReady ? ',unit,box_spec' : ''))
                ->order('value_id', 'asc')->select()->toArray();
            $mismatch = [];
            if (count($dbRows) !== count($rows)) {
                $mismatch['sku_count'] = ['want' => count($rows), 'actual' => count($dbRows)];
            }
            $byVid = [];
            foreach ($dbRows as $d) $byVid[(int)$d['value_id']] = $d;
            foreach ($rows as $i => $r) {
                $vid = (int)($finalIds[$i] ?? 0);
                $got = $byVid[$vid] ?? null;
                if (!$got) {
                    $mismatch['row' . $i] = ['want' => 'exists', 'actual' => 'missing'];
                    continue;
                }
                if ((string)$got['sku'] !== (string)$r['name']) {
                    $mismatch['row' . $i . '.sku'] = ['want' => (string)$r['name'], 'actual' => (string)$got['sku']];
                }
                if (abs((float)$got['price'] - (float)$r['price']) > 0.0001) {
                    $mismatch['row' . $i . '.price'] = ['want' => (float)$r['price'], 'actual' => (float)$got['price']];
                }
                if ((int)$got['stock'] !== (int)$r['stock']) {
                    $mismatch['row' . $i . '.stock'] = ['want' => (int)$r['stock'], 'actual' => (int)$got['stock']];
                }
                if (abs((float)$got['cost'] - (float)$r['cost_db']) > 0.0001) {
                    $mismatch['row' . $i . '.cost'] = ['want' => (float)$r['cost_db'], 'actual' => (float)$got['cost']];
                }
                if ($unitColsReady) {
                    if ((string)($got['unit'] ?? '') !== (string)$r['unit']) {
                        $mismatch['row' . $i . '.unit'] = ['want' => (string)$r['unit'], 'actual' => (string)($got['unit'] ?? '')];
                    }
                    if ((string)($got['box_spec'] ?? '') !== (string)$r['box_spec']) {
                        $mismatch['row' . $i . '.box_spec'] = ['want' => (string)$r['box_spec'], 'actual' => (string)($got['box_spec'] ?? '')];
                    }
                }
                if (abs((float)($got['weight'] ?? 0) - (float)$r['weight']) > 0.0001) {
                    $mismatch['row' . $i . '.weight'] = ['want' => (float)$r['weight'], 'actual' => (float)($got['weight'] ?? 0)];
                }
            }
            $pNow = Db::name('store_product')->where('product_id', $pid)->field('spec_type,price,stock,cost,unit_name')->find() ?: [];
            if ((int)($pNow['spec_type'] ?? -1) !== $specType) {
                $mismatch['product.spec_type'] = ['want' => $specType, 'actual' => (int)($pNow['spec_type'] ?? -1)];
            }
            if ($specType === 1) {
                $attrGot = (string)(Db::name('store_product_attr')->where('product_id', $pid)->value('attr_values') ?? '');
                if ($attrGot !== $attrValuesWant) {
                    $mismatch['attr.attr_values'] = ['want' => $attrValuesWant, 'actual' => $attrGot];
                }
            }
            if ($mismatch) {
                throw new V6WriteException(500, 'READBACK_MISMATCH', '保存后回读不一致，已回滚，请联系平台', ['mismatch' => $mismatch]);
            }

            // 7) SPU 同步（失败只记日志、不回滚本单主表，与既有通道一致）
            $spuSynced = app()->make(SpuSyncService::class)->safeSync($pid, $merId);
            $read = $this->readBack($merId, $pid);

            V6WriteSupport::audit(
                'product.merchant.price_update',
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($read['product']['bar_code'] ?? '')],
                    'before' => $beforeSnapshot,
                    'after' => [
                        'spec_type' => $specType,
                        'sku_count' => count($rows),
                        'price' => (float)($read['product']['price'] ?? 0),
                        'cost' => (float)($read['product']['cost'] ?? 0),
                        'stock' => (int)($read['product']['stock'] ?? 0),
                        'sku_structure_changed' => 1,
                        'cost@pending' => $costPendingOn ? ($costPendingPayload[ProductMaterialPendingService::SKU_COST_KEY] ?? null) : null,
                        'spu_synced' => $spuSynced ? 1 : 0,
                    ],
                    'merchant_id' => $merId,
                    'remark' => ($costPendingOn
                            ? '商户改价/改库存/改规格 + 提交供货价审核（'
                            : '商户改价/改库存/改规格（')
                        . V6WriteSupport::cut((string)($read['product']['store_name'] ?? ''), 40) . '）'
                        . $this->identityRemark($identity),
                ],
                array_merge(V6WriteSupport::requestMeta(), ['operator' => $operator, 'source' => 'merchant']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'update'],
                true
            );

            return [
                'product_id' => $pid,
                'mer_id' => $merId,
                'audit_status' => (int)$read['audit_status'],
                'audit_status_text' => self::AUDIT_STATUS_TEXT[(int)$read['audit_status']] ?? '',
                'is_show' => (int)($read['product']['is_show'] ?? 0),
                'message' => $costPendingOn
                    ? '规格与售价/库存已生效；供货价已提交平台审核，审核期间仍按原供货价结算'
                    : '已保存（规格与售价/库存已生效，不触发重新审核）',
                'cost_pending' => $costPendingOn ? 1 : 0,
                'cost_pending_hint' => $costPendingOn ? '供货价修改需平台审核，审核期间按原供货价结算' : '',
                'cost_pending_reason' => $costPendingReason,
                'audit' => [
                    'cost_pending' => $costPendingOn ? 1 : 0,
                    'cost_pending_hint' => $costPendingOn ? '供货价修改需平台审核，审核期间按原供货价结算' : '',
                    'cost_pending_reason' => $costPendingReason,
                    'pending_fields' => $costPendingOn ? array_keys(ProductMaterialPendingService::load($pid)) : [],
                    'kept_online' => (int)($read['product']['is_show'] ?? 0) === 1 ? 1 : 0,
                    'message' => $costPendingOn
                        ? '供货价已提交平台审核；审核期间仍按原供货价结算'
                        : '已保存（当前状态不需要平台审核）',
                ],
                'pending_cost' => $costPendingOn ? ProductMaterialPendingService::pendingCostOf($pid) : null,
                'price_stock_applied' => 1,
                'pending_fields' => $costPendingOn ? array_keys(ProductMaterialPendingService::load($pid)) : [],
                'missing_cost' => 0,
                'missing_cost_hint' => '',
                'product' => $read['product'],
                'sku_count' => (int)$read['sku_count'],
                'tier_count' => (int)$read['tier_count'],
                'spu_synced' => $spuSynced ? 1 : 0,
                'operator' => $this->operatorOut($operator, $identity),
                'readback' => 1,
                'sku_structure_changed' => 1,
            ];
        });

        return $out;
    }

    /**
     * 多规格商品：主表 price（列表/搜索「最低价格」）必须等于可见 SKU 最低价。
     * 单规格不在此改（patchPriceStock 已把商品级值同步到唯一 SKU）。
     */
    private function recountMinPrice(int $productId): void
    {
        $p = Db::name('store_product')->where('product_id', $productId)->field('spec_type')->find();
        if (!$p || (int)($p['spec_type'] ?? 0) !== 1) return;
        $min = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->where('is_show', 1)->min('price');
        if ($min === null || $min === false) return;
        Db::name('store_product')->where('product_id', $productId)->update(['price' => round((float)$min, 2)]);
    }

    // ==================================================================
    // 提交审核
    // ==================================================================

    /**
     * POST /m6/api/product/submit/:id
     * 幂等：已是待审 → 直接返回当前状态（不刷 submit_time）；已通过且在售 → 409 ALREADY_LIVE。
     */
    public function submit(array $payload, array $ctx, int $merId, int $productId): array
    {
        $identity = $this->identityOf($ctx, $merId);
        $uid = (int)$identity['uid'];
        $adminId = (int)$identity['merchant_admin_id'];
        $this->assertTenant($payload, $merId);
        $merId = $this->assertWriteScope($ctx, $merId, $uid); // F-1：mer_id 只认 token
        if ($productId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少商品 ID', ['field' => 'id']);
        }
        $read = $this->readBack($merId, $productId);
        $status = (int)$read['audit_status'];
        $operator = V6WriteSupport::merchantOperator($ctx);
        $repo = $this->repoFor($identity, $merId);

        if ($status === self::AUDIT_PENDING) {
            return $this->submitResponse($read, $merId, $adminId, $operator, $identity, '商品已在审核队列中，请等待平台审核', true);
        }
        if ($status === self::AUDIT_APPROVED && (int)($read['product']['is_show'] ?? 0) === 1) {
            throw new V6WriteException(409, 'ALREADY_LIVE', '商品已审核通过并在售，无需再次提交审核', [
                'audit_status' => $status,
                'is_show' => (int)($read['product']['is_show'] ?? 0),
            ]);
        }
        // 合规结构前置校验：明确到字段（含平台 5+2 的贮存条件）
        $missing = $this->complianceMissing($read['ext']);
        if ($missing) {
            throw new V6WriteException(400, 'COMPLIANCE_MISSING', '预包装合规信息未填完整，不能提交审核：'
                . implode('、', array_column($missing, 'name')), ['missing' => $missing]);
        }

        $out = Db::transaction(function () use ($uid, $repo, $merId, $productId, $adminId, $operator, $status, $identity) {
            // 与平台提交同口径的完整发布校验（基础四项/SKU/档位价/合规/成本）
            try {
                $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find() ?: [];
                ProductPublishGuardService::assertSubmittable($productId, $product, $this->extRow($productId));
                $res = $repo->publish($uid, $productId);
            } catch (ValidateException $e) {
                throw new V6WriteException(400, 'SUBMIT_BLOCKED', $e->getMessage(), ['field' => $this->guessField((string)$e->getMessage())]);
            }
            $after = $this->readBack($merId, $productId);
            $this->assertAuditStateAfterSubmit($after, $status !== self::AUDIT_PENDING);

            V6WriteSupport::audit(
                'product.merchant.submit',
                [
                    'target' => ['type' => 'product', 'id' => $productId, 'sn' => (string)($after['product']['bar_code'] ?? '')],
                    'before' => ['audit_status' => $status],
                    'after' => [
                        'audit_status' => (int)$after['audit_status'],
                        'submit_time' => (string)($after['ext']['submit_time'] ?? ''),
                        'is_show' => (int)($after['product']['is_show'] ?? 0),
                    ],
                    'merchant_id' => $merId,
                    'remark' => '商户提交商品审核（' . V6WriteSupport::cut((string)($after['product']['store_name'] ?? ''), 40) . '）'
                        . $this->identityRemark($identity),
                ],
                array_merge(V6WriteSupport::requestMeta(), ['operator' => $operator, 'source' => 'merchant']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'submit'],
                true
            );

            return $this->submitResponse($after, $merId, $adminId, $operator, $identity, (string)($res['message'] ?? '已提交审核'), false);
        });

        return $out;
    }

    /** 提交后的统一响应 + 断言（读回必须是真的审核状态，不许假成功） */
    private function submitResponse(array $read, int $merId, int $adminId, array $operator, array $identity, string $message, bool $replayed): array
    {
        $status = (int)$read['audit_status'];
        return [
            'product_id' => (int)$read['product']['product_id'],
            'mer_id' => $merId,
            'audit_status' => $status,
            'audit_status_text' => self::AUDIT_STATUS_TEXT[$status] ?? '',
            'submit_time' => (string)($read['ext']['submit_time'] ?? ''),
            'is_show' => (int)($read['product']['is_show'] ?? 0),
            'in_audit_queue' => $status === self::AUDIT_PENDING ? 1 : 0,
            'auto_approved' => $status === self::AUDIT_APPROVED ? 1 : 0,
            'audit_switch_on' => ProductAuditConfig::required() ? 1 : 0,
            'message' => $message,
            'replayed' => $replayed ? 1 : 0,
            'operator' => $this->operatorOut($operator, $identity),
            'readback' => 1,
        ];
    }

    /**
     * 提交后审核态断言：
     *  - 平台审核开关 ON → audit_status 必须是 1（待审核）且 submit_time 有值；
     *  - 开关 OFF（免审核直上架）→ audit_status 必须是 3（已通过）且 is_show=1；
     *  - 其它组合说明没真正写进去 → 500，绝不返回「成功」。
     */
    private function assertAuditStateAfterSubmit(array $read, bool $mustCheck): void
    {
        if (!$mustCheck) return;
        $status = (int)$read['audit_status'];
        $switchOn = ProductAuditConfig::required();
        if ($switchOn) {
            if ($status !== self::AUDIT_PENDING || (string)($read['ext']['submit_time'] ?? '') === '') {
                throw new V6WriteException(500, 'READBACK_MISMATCH', '提交审核后回读异常：审核状态未落库', [
                    'audit_status' => $status,
                    'submit_time' => (string)($read['ext']['submit_time'] ?? ''),
                    'audit_switch_on' => 1,
                ]);
            }
            return;
        }
        if ($status !== self::AUDIT_APPROVED || (int)($read['product']['is_show'] ?? 0) !== 1) {
            throw new V6WriteException(500, 'READBACK_MISMATCH', '提交后回读异常：免审核自动通过状态未落库', [
                'audit_status' => $status,
                'is_show' => (int)($read['product']['is_show'] ?? 0),
                'audit_switch_on' => 0,
            ]);
        }
    }

    // ==================================================================
    // 草稿箱
    // ==================================================================

    /**
     * GET /m6/api/product/detail/:id
     * 草稿箱「继续编辑」/ 列表「编辑」回显用：详情 + 表单可直接回灌的 form 结构。
     */
    public function detail(int $merId, int $productId): array
    {
        $read = $this->readBack($merId, $productId);
        $status = (int)$read['audit_status'];
        $ext = (array)$read['ext'];
        $attrs = Db::name('store_product_attr')->where('product_id', $productId)
            ->field('attr_name,attr_values')->select()->toArray();
        $attrList = [];
        foreach ($attrs as $a) {
            $attrList[] = ['name' => (string)$a['attr_name'], 'values' => V6Support::toArray($a['attr_values'])];
        }
        // 合规（外部 key 口径，缺列不编造 → 空串）
        $compliance = [];
        foreach (['producer', 'license_no', 'net_content', 'shelf_life', 'exec_standard', 'origin', 'storage_temp',
                     'packaging_image', 'import_docs', 'brand_name', 'variety', 'standard_no', 'box_spec'] as $col) {
            $compliance[$col] = (string)($ext[$col] ?? '');
        }
        $skus = array_map(static function ($s) {
            // 规格名可自由命名后，sku 列不再等于规格值拼串 —— detail（规格值组合）取库里的 detail 列，
            // 只有历史行没有 detail 时才退回按 sku 列拆（那时 sku 就是拼串）。
            $combo = SkuNameService::comboOfRow((array)$s);
            return [
                'value_id' => (int)$s['value_id'],
                'unique' => (string)$s['unique'],
                // sku = 规格显示名（运营自定义；历史行等于规格值拼串），name 同值，给前端语义化用
                'sku' => (string)$s['sku'],
                'name' => (string)$s['sku'],
                'combo' => $combo,
                'detail' => $combo === '' ? [] : explode(',', $combo),
                'price' => $s['price'],
                'cost' => $s['cost'],
                'stock' => (int)$s['stock'],
                'is_show' => (int)$s['is_show'],
                // 每个规格自己的售卖单位 / 包装规格（缺失已在 readBack 回退商品级）
                'unit' => (string)($s['unit'] ?? ''),
                'box_spec' => (string)($s['box_spec'] ?? ''),
            ];
        }, (array)$read['skus']);
        // 2026-12-23 取消多档位价：详情不再下发档位（历史数据保留归档）
        $tiers = [];
        $product = (array)$read['product'];
        // 2026-12-20 G2/G6：详情下发「待审供货价」——商品级 pending_cost + 每个 SKU 一行 pending_cost（原→新）。
        // 与审核台 cost_impact 同源（ProductMaterialPendingService::pendingCostOf），字段缺失即无待审，不编造。
        $pendingCostDetail = \app\common\services\meishida\ProductMaterialPendingService::pendingCostOf($productId, $product);
        if ($pendingCostDetail && !empty($pendingCostDetail['sku_diff'])) {
            $pendingByVid = [];
            foreach ($pendingCostDetail['sku_diff'] as $d) {
                $pendingByVid[(int)$d['value_id']] = [
                    'old'   => $d['old'],
                    'new'   => $d['new'],
                    'delta' => $d['delta'],
                    'sku'   => $d['sku'],
                ];
            }
            foreach ($skus as $i => $s) {
                $skus[$i]['pending_cost'] = $pendingByVid[(int)$s['value_id']] ?? null;
            }
        }
        $delivery = array_values(array_filter(array_map('intval', explode(',', (string)($product['delivery_way'] ?? '')))));

        // 2026-12-19 商品文案 5 段回读（字段名与小程序 MerchantProductController::detail() 完全一致）
        // 详情真源 = eb_store_product_content.content（type=0 段落 HTML）→ 按仓储同一条规则转回多行纯文本；
        // 3 个参数真源 = eb_meishida_product_ext.product_advantage / fit_store / recommend_way。
        // 全选填：未填一律回空串（不返回 null/不编造），便于前端「未填写」判定与保存后回读断言。
        $contentText = '';
        try {
            $contentText = app()->make(MerchantProductRepository::class)->contentTextOf((int)$productId);
        } catch (\Throwable $e) {
            $contentText = '';
        }
        $productParams = [
            'advantage' => (string)($ext['product_advantage'] ?? ''),
            'fit_store' => (string)($ext['fit_store'] ?? ''),
            'recommend' => (string)($ext['recommend_way'] ?? ''),
        ];
        // 顶层 product 也带一份（与小程序 detail 的 product.content_text / product.product_params 同构）
        $product['content_text'] = $contentText;
        $product['product_params'] = $productParams;

        return [
            'product_id' => (int)$product['product_id'],
            'mer_id' => $merId,
            // 2026-12-20 配送方式（老板 1+2+3）：
            //   · ways        = 当前**对外生效**的配送方式（旧值；在售改配送走待审区期间不变）
            //   · pending_ways= 待审区里的新配送方式（没有则空数组），供详情页显示「待审：同城配送」
            //   · default_ways= 新建商品默认值（有同城履约能力 [1,3]，否则 [1,2]）
            //   · has_local_delivery = 该商户是否有同城履约能力（判据见 MerchantLocalDeliveryService::evidence）
            'delivery' => [
                'ways'               => $delivery,
                'ways_text'          => MerchantLocalDeliveryService::text(implode(',', $delivery)),
                'pending_ways'       => self::pendingDeliveryWays($productId),
                'has_pending'        => ProductMaterialPendingService::load($productId) ? 1 : 0,
                'default_ways'       => MerchantLocalDeliveryService::defaultWays($merId),
                'has_local_delivery' => MerchantLocalDeliveryService::hasLocalCapability($merId) ? 1 : 0,
                'options'            => MerchantLocalDeliveryService::options(),
            ],
            'audit_status' => $status,
            'audit_status_text' => self::AUDIT_STATUS_TEXT[$status] ?? '',
            'is_show' => (int)$product['is_show'],
            'editable' => in_array($status, [self::AUDIT_DRAFT, self::AUDIT_REJECTED], true) ? 'all' : 'price_stock',
            // 2026-12-27：资料变更由商户自行修改、保存即生效，不再随审核态锁定（仅供货价仍需平台审核）
            'material_editable' => 1,
            'material_locked' => 0,
            'can_submit' => in_array($status, [self::AUDIT_DRAFT, self::AUDIT_REJECTED], true) ? 1 : 0,
            'can_delete' => in_array($status, [self::AUDIT_DRAFT, self::AUDIT_REJECTED], true) ? 1 : 0,
            'product' => $product,
            'attrs' => $attrList,
            'skus' => $skus,
            'tiers' => $tiers,
            'compliance' => $compliance,
            'compliance_missing' => $this->complianceMissing($ext),
            // G2：详情抽屉/编辑页直接读这个（刷新后不丢；不再依赖列表行本地兜底）
            'pending_cost' => $pendingCostDetail,
            // FE 直接灌表单的同构结构（字段名与 create/update 入参一致）
            'form' => [
                'store_name' => (string)$product['store_name'],
                'cate_id' => (int)$product['cate_id'],
                'subtitle' => (string)($product['store_info'] ?? ''),
                'keyword' => (string)($product['keyword'] ?? ''),
                'unit' => (string)($product['unit_name'] ?? '件'),
                // 商品级包装规格（单规格时与 SKU 行同源；多规格以 skus[].box_spec 为准）
                'box_spec' => (string)($ext['box_spec'] ?? ''),
                'brand' => (string)($ext['brand_name'] ?? ''),
                'image' => (string)$product['image'],
                'slider_images' => (array)$product['slider_images'],
                // 2026-12-20：库里没值（历史 NULL）时按「商户类型」兜底默认值，不再硬编码全选 3 种。
                // 注意这是**对外生效值**（旧值）：在售商品改配送方式走待审区时，这里仍是旧值，见下方 delivery.pending_ways。
                'delivery_ways' => $delivery ?: MerchantLocalDeliveryService::defaultWays($merId),
                'spec_type' => (int)$product['spec_type'],
                'price' => $product['price'],
                'cost' => $product['cost'],
                'stock' => (int)$product['stock'],
                'attrs' => $attrList,
                'skus' => $skus,
                'tiers' => $tiers,
                'compliance' => [
                    'producer' => $compliance['producer'],
                    'sc_no' => $compliance['license_no'],
                    'net_content' => $compliance['net_content'],
                    'shelf_life' => $compliance['shelf_life'],
                    'exec_standard' => $compliance['exec_standard'],
                    'origin' => $compliance['origin'],
                    'storage_temp' => $compliance['storage_temp'],
                    'packshot' => $compliance['packaging_image'],
                ],
                // 2026-12-19 商品文案 5 段（全选填；未填 = 空串，不编造）
                'content_text' => $contentText,
                'product_params' => $productParams,
            ],
            // 2026-12-19 商品文案 5 段（顶层再带一份，便于平台/其它调用方直接取）
            'content_text' => $contentText,
            'product_params' => $productParams,
            'readback' => 1,
        ];
    }

    /**
     * POST /m6/api/product/delete/:id
     * 商户删除自己的商品（软删 is_del=1，写入平台后台回收站可恢复）。
     * 口径（2026-12-30）：
     *   · 草稿(0) / 已驳回(2) / 待审核(1) / 已通过(3，含在售 / 已下架 / 缺货) 一律可删；
     *   · 唯一硬闸门 = 在途订单（未删单且未完成/未退款）：有则 409 PRODUCT_IN_USE，建议先下架、订单完成后再删；
     *   · 删除同时下架（is_show=0）并同步 SPU 隐藏；清掉待审变更（在售商品的 audit_status 回到已通过）；
     *   · 写 eb_meishida_product_recycle（与平台删除同结构，平台回收站可查看/恢复）。
     */
    public function deleteDraft(array $payload, array $ctx, int $merId, int $productId): array
    {
        $adminId = (int)($ctx['admin']['merchant_admin_id'] ?? 0);
        $this->assertTenant($payload, $merId);
        if ($productId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少商品 ID', ['field' => 'id']);
        }
        $read = $this->readBack($merId, $productId);
        $status = (int)$read['audit_status'];
        $p = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $productId]);
        }
        if ((int)$p['mer_id'] !== $merId) {
            throw new V6WriteException(403, 'TENANT_MISMATCH', '无权操作其它品牌的商品', ['missing' => 'mer.scope', 'product_id' => $productId]);
        }

        // 在售/上架中有货：商户需先下架，再删除（与前端「先下架并继续」引导同口径）
        $isOnSaleNow = (int)($p['is_show'] ?? 0) === 1
            && (int)($p['status'] ?? 0) === 1
            && (int)($p['stock'] ?? 0) > 0;
        if ($isOnSaleNow) {
            throw new V6WriteException(
                409,
                'PRODUCT_ON_SALE',
                '该商品正在在售，不能直接删除，请先下架后再删除',
                [
                    'product_id' => $productId,
                    'advice' => 'off_shelf',
                    'can_off_shelf' => 1,
                    'is_show' => 1,
                    'status' => (int)($p['status'] ?? 0),
                    'stock' => (int)($p['stock'] ?? 0),
                    'audit_status' => $status,
                    'hint' => '在售商品需先下架（下架后买家立即看不到，可随时重新上架），下架成功后再删除；历史订单不受影响',
                ]
            );
        }

        // 在途订单闸门（与平台删除 V6ProductDeleteService 同口径）
        $o = null;
        try {
            /** @var V6ProductDeleteService $delSvc */
            $delSvc = app()->make(V6ProductDeleteService::class);
            $o = $delSvc->orderRefsMap([$productId])[$productId] ?? null;
        } catch (V6WriteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '订单引用校验服务暂不可用，请稍后重试');
        }
        $inflight = $o ? (int)$o['inflight'] : 0;
        if ($inflight > 0) {
            throw new V6WriteException(
                409,
                'PRODUCT_IN_USE',
                '该商品有 ' . $inflight . ' 笔在途订单，不能删除，可先下架；订单完成后再删除',
                [
                    'product_id' => $productId,
                    'order_count' => $inflight,
                    'unpaid_count' => (int)($o['unpaid'] ?? 0),
                    'paid_inflight_count' => (int)($o['paid_inflight'] ?? 0),
                    'order_ids' => array_slice((array)($o['order_ids'] ?? []), 0, 5),
                    'advice' => 'off_shelf',
                ]
            );
        }

        $operator = V6WriteSupport::merchantOperator($ctx);
        $reqMeta = V6WriteSupport::requestMeta();
        $now = V6WriteSupport::now();
        $wasOnSale = (int)($p['is_show'] ?? 0) === 1;
        $extRow = is_array($read['ext'] ?? null) ? $read['ext'] : [];
        $pendingRaw = trim((string)($extRow['pending_payload'] ?? ''));
        $hadPending = $pendingRaw !== '';
        $salePrice = (float)($p['min_price'] ?? 0) > 0 ? (float)$p['min_price'] : (float)($p['price'] ?? 0);
        $orderRef = [
            'inflight_count' => 0,
            'unpaid_count' => 0,
            'paid_inflight_count' => 0,
            'historical_count' => $o ? (int)$o['historical'] : 0,
            'order_ids' => $o ? array_slice((array)($o['order_ids'] ?? []), 0, 20) : [],
        ];
        $profitRef = ['count' => 0, 'order_ids' => []];
        $before = [
            'product_id' => $productId,
            'store_name' => (string)$p['store_name'],
            'bar_code' => (string)($p['bar_code'] ?? ''),
            'mer_id' => $merId,
            'cate_id' => (int)($p['cate_id'] ?? 0),
            'price' => $salePrice > 0 ? round($salePrice, 2) : null,
            'stock' => isset($p['stock']) ? (int)$p['stock'] : null,
            'status' => (int)($p['status'] ?? 0),
            'status_text' => V6ProductService::STATUS_TEXT[(int)($p['status'] ?? 0)] ?? '未知',
            'is_show' => (int)($p['is_show'] ?? 0),
            'is_del' => 0,
            'image' => (string)($p['image'] ?? ''),
            'order_ref' => $orderRef,
            'profit_ref' => $profitRef,
            'snapshot_at' => $now,
        ];

        $out = Db::transaction(function () use ($merId, $productId, $adminId, $operator, $reqMeta, $read, $p, $extRow, $now, $status, $wasOnSale, $hadPending, $before, $orderRef, $profitRef) {
            // 与平台删除同口径：只置 is_del/is_show 与清定时，不抹掉 status（恢复后仍能回到原状态口径）
            $affected = Db::name('store_product')
                ->where('product_id', $productId)->where('mer_id', $merId)->where('is_del', 0)
                ->update([
                    'is_del' => 1,
                    'is_show' => 0,
                    'auto_on_time' => null,
                    'auto_off_time' => null,
                ]);
            if ($affected <= 0) {
                throw new V6WriteException(409, 'ALREADY_DELETED', '商品已删除，请刷新后查看', ['product_id' => $productId]);
            }
            // 待审区：删除即撤回待审变更；不能留下「待审核但无待审内容」的僵尸态：
            //   已通过过的商品（audit_time 非空，含在售改价待审 kept_online）清待审后回已通过；
            //   从未通过过的新商品待审删除后回草稿（恢复后仍是草稿可编辑）。
            $extPatch = ['pending_payload' => null, 'pending_time' => null, 'update_time' => $now];
            if ($status === self::AUDIT_PENDING) {
                $hadAuditTime = trim((string)Db::name('meishida_product_ext')->where('product_id', $productId)->value('audit_time')) !== '';
                $extPatch['audit_status'] = $hadAuditTime ? self::AUDIT_APPROVED : self::AUDIT_DRAFT;
                $extPatch['reject_reason'] = '';
            } elseif ($wasOnSale && $status === self::AUDIT_APPROVED) {
                $extPatch['audit_status'] = self::AUDIT_APPROVED;
                $extPatch['reject_reason'] = '';
            }
            try {
                Db::name('meishida_product_ext')->where('product_id', $productId)->update($extPatch);
            } catch (\Throwable $e) {
                if ($hadPending) {
                    throw new V6WriteException(500, 'READBACK_MISMATCH', '删除时清理待审变更失败，已回滚');
                }
            }

            // 回收站记录（平台后台「商品回收站」可查看与恢复）
            $batchNo = 'MD' . date('YmdHis') . substr(md5(uniqid('', true)), 0, 6);
            $rec = Db::name('meishida_product_recycle')->where('product_id', $productId)->find();
            $recycle = [
                'mer_id' => $merId,
                'store_name' => V6WriteSupport::cut((string)$p['store_name'], 128),
                'state' => 1,
                'delete_reason' => '商户自行删除',
                'batch_no' => $batchNo,
                'deleted_by' => $adminId,
                'deleted_by_account' => V6WriteSupport::cut((string)($operator['account'] ?? ''), 32),
                'deleted_by_name' => V6WriteSupport::cut(trim((string)($operator['name'] ?? '')) . '（商户）', 64),
                'deleted_ip' => V6WriteSupport::cut((string)($reqMeta['ip'] ?? ''), 64),
                'deleted_at' => $now,
                'before_json' => V6WriteSupport::canonical($before),
                'ref_json' => V6WriteSupport::canonical(['order' => $orderRef, 'profit' => $profitRef]),
                'restored_by' => 0,
                'restored_by_name' => '',
                'restored_at' => null,
                'purged_by' => 0,
                'purged_by_name' => '',
                'purged_at' => null,
                'update_time' => $now,
            ];
            if ($rec) {
                $recycle['delete_count'] = (int)$rec['delete_count'] + 1;
                Db::name('meishida_product_recycle')->where('id', (int)$rec['id'])->update($recycle);
            } else {
                $recycle['product_id'] = $productId;
                $recycle['delete_count'] = 1;
                $recycle['create_time'] = $now;
                Db::name('meishida_product_recycle')->insert($recycle);
            }

            $row = (array)(Db::name('store_product')->where('product_id', $productId)->find() ?: []);
            if ((int)($row['is_del'] ?? 0) !== 1) {
                throw new V6WriteException(500, 'READBACK_MISMATCH', '删除后回读异常：is_del 未置 1，已回滚');
            }
            V6WriteSupport::audit(
                'product.merchant.delete_draft',
                [
                    'target' => ['type' => 'product', 'id' => $productId, 'sn' => (string)($row['bar_code'] ?? '')],
                    'before' => [
                        'is_del' => 0,
                        'audit_status' => (int)$read['audit_status'],
                        'is_show' => (int)($p['is_show'] ?? 0),
                        'status' => (int)($p['status'] ?? 0),
                    ],
                    'after' => ['is_del' => 1, 'is_show' => 0, 'recycle_state' => 1, 'pending_cleared' => $hadPending ? 1 : 0],
                    'merchant_id' => $merId,
                    'remark' => '商户删除商品（软删，进回收站）：' . V6WriteSupport::cut((string)$p['store_name'], 40)
                        . '；删除前状态：' . (self::AUDIT_STATUS_TEXT[$status] ?? (string)$status) . ($wasOnSale ? ' · 在售' : ''),
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'merchant']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'delete'],
                true
            );
            return ['deleted_at' => $now, 'batch_no' => $batchNo];
        });

        // 删除后清理缓存 + SPU 隐藏（best-effort；与平台删除 afterChange 同口径）
        try {
            Cache::tag('get_product')->clear();
            cache('_get_content_' . $productId, null);
        } catch (\Throwable $e) {
        }
        try {
            app()->make(SpuRepository::class)->changeStatus($productId, 0);
        } catch (\Throwable $e) {
            try {
                Db::name('store_spu')->where('product_id', $productId)->update(['status' => 0]);
            } catch (\Throwable $ignore) {
            }
        }

        $msg = $status === self::AUDIT_DRAFT
            ? '草稿已删除（可在平台后台回收站恢复）'
            : '商品已删除（可在平台后台回收站恢复）';
        return [
            'product_id' => $productId,
            'mer_id' => $merId,
            'deleted' => 1,
            'soft_delete' => 1,
            'is_del' => 1,
            'audit_status' => $status,
            'was_on_sale' => $wasOnSale ? 1 : 0,
            'pending_cleared' => $hadPending ? 1 : 0,
            'message' => $msg,
            'operator' => ['merchant_admin_id' => $adminId, 'account' => (string)($operator['account'] ?? '')],
            'readback' => 1,
            'batch_no' => (string)$out['batch_no'],
            'deleted_at' => (string)$out['deleted_at'],
        ];
    }

    /**
     * POST /m6/api/product/delete/batch
     * 批量删除（单次 ≤50；逐条独立事务 + 逐条结果，在途订单等失败项不影响其它商品）。
     */
    public function deleteBatch(array $params, array $ctx, int $merId): array
    {
        $raw = $params['ids'] ?? ($params['product_ids'] ?? []);
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        $ids = array_values(array_filter(array_unique(array_map('intval', (array)$raw)), static function ($v) {
            return $v > 0;
        }));
        if (!$ids) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请先勾选商品', ['field' => 'ids']);
        }
        if (count($ids) > 50) {
            throw new V6WriteException(400, 'BATCH_TOO_LARGE', '单次最多处理 50 件，请分批处理', [
                'field' => 'ids', 'limit' => 50, 'count' => count($ids),
            ]);
        }
        $success = 0;
        $failed = 0;
        $results = [];
        foreach ($ids as $id) {
            try {
                $r = $this->deleteDraft(['product_id' => $id], $ctx, $merId, $id);
                $success++;
                $results[] = ['product_id' => $id, 'ok' => true, 'code' => 'OK', 'message' => (string)($r['message'] ?? '已删除')];
            } catch (V6WriteException $e) {
                $failed++;
                $results[] = ['product_id' => $id, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                $failed++;
                $results[] = ['product_id' => $id, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
            }
        }
        return [
            'total' => count($ids),
            'success' => $success,
            'failed' => $failed,
            'results' => $results,
            'message' => '已删除 ' . $success . ' 件' . ($failed > 0 ? '，' . $failed . ' 件未删除' : ''),
        ];
    }

    /**
     * GET /m6/api/product/draft/list
     * 真数据源：eb_store_product JOIN eb_meishida_product_ext，audit_status=0（草稿）
     * （status=rejected 时返回 2=已驳回，供商户改后重提）。
     * 修复：旧实现用 product/list?status=draft，后端不识别 draft 语义 → 与非法状态同为 0 条。
     */
    public function draftList(array $params, int $merId): array
    {
        [$page, $pageSize] = V6Support::pageParams(app('request'));
        $statusParam = strtolower(trim((string)($params['status'] ?? 'draft')));
        $auditStatus = $statusParam === 'rejected' ? self::AUDIT_REJECTED : self::AUDIT_DRAFT;
        $keyword = trim((string)($params['keyword'] ?? ''));

        $q = Db::name('store_product')->alias('p')
            ->join('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.mer_id', $merId)
            ->where('p.is_del', 0)
            ->where('e.audit_status', $auditStatus);
        if ($keyword !== '') {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
            $q->where(function ($sub) use ($like) {
                $sub->whereLike('p.store_name', $like)->whereOr('p.bar_code', 'like', $like);
            });
        }
        $total = (int)(clone $q)->count();
        $rows = $q->field('p.product_id,p.store_name,p.image,p.cate_id,p.cate_code,p.unit_name,p.price,p.cost,p.stock,'
            . 'p.spec_type,p.is_show,p.status,p.create_time,e.audit_status,e.reject_reason,e.submit_time,e.update_time')
            ->order('e.update_time', 'desc')->order('p.product_id', 'desc')
            ->page($page, $pageSize)->select()->toArray();

        $ids = array_map(static fn($r) => (int)$r['product_id'], $rows);
        $cates = $this->cateNames(array_column($rows, 'cate_id'));
        $skuCounts = [];
        if ($ids) {
            foreach (Db::name('store_product_attr_value')->whereIn('product_id', $ids)
                         ->field('product_id,COUNT(*) c')->group('product_id')->select()->toArray() as $r) {
                $skuCounts[(int)$r['product_id']] = (int)$r['c'];
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $ext = ['audit_status' => (int)$r['audit_status'], 'submit_time' => $r['submit_time'], 'reject_reason' => $r['reject_reason']];
            $list[] = [
                'product_id' => $pid,
                'store_name' => (string)$r['store_name'],
                'image' => (string)$r['image'],
                'cate_id' => (int)$r['cate_id'],
                'cate_code' => (string)($r['cate_code'] ?? ''),
                'cate_name' => $cates[(int)$r['cate_id']] ?? null,
                'unit_name' => (string)$r['unit_name'],
                'price' => V6Support::moneyOrNull($r['price']),
                'cost' => V6Support::moneyOrNull($r['cost']),
                'stock' => (int)$r['stock'],
                'spec_type' => (int)$r['spec_type'],
                'sku_count' => $skuCounts[$pid] ?? 0,
                'tier_count' => 0,
                'audit_status' => (int)$r['audit_status'],
                'audit_status_text' => self::AUDIT_STATUS_TEXT[(int)$r['audit_status']] ?? '',
                'reject_reason' => (string)($r['reject_reason'] ?? ''),
                'compliance_missing' => $this->complianceMissing($ext),
                'create_time' => (string)($r['create_time'] ?? ''),
                'update_time' => (string)($r['update_time'] ?? ''),
            ];
        }
        return V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'status' => $auditStatus === self::AUDIT_REJECTED ? 'rejected' : 'draft',
            'caliber' => [
                'source' => 'eb_store_product JOIN eb_meishida_product_ext',
                'rule' => 'audit_status=' . $auditStatus . '（0=草稿 / 2=已驳回待修改）· is_del=0 · mer_id 取自登录 token',
            ],
        ]);
    }

    // ==================================================================
    // 类目树（平台目录 eb_store_category，mer_id=0，72 个节点）
    // ==================================================================

    /**
     * GET /m6/api/product/category/tree
     * 数据源：eb_store_category（mer_id=0 & is_show=1，生产 72 条）——与商品 cate_id 同一空间；
     * 旁路补 cate_code：eb_msd_cate_migrate_map（old_category_id → new_code）反查，再用 msd_cate_def 校验 tier=2。
     * selectable=1 仅「有 v3 编码的二级类目」（新建商品必须落到二级，避免 C 端分类页取不到）。
     */
    public function categoryTree(int $merId): array
    {
        $rows = Db::name('store_category')->where('mer_id', 0)->where('is_show', 1)
            ->order('sort asc,store_category_id asc')
            ->field('store_category_id,pid,cate_name,level,sort')->select()->toArray();
        if (!$rows) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '类目服务暂不可用（平台类目为空）');
        }
        // 旧分类 id → v3 二级编码
        // 注意：msd_cate_* 是**无 eb_ 前缀**的表（与 CateDefRepository / ProductImportService 同源用法），
        //       必须用 Db::table()；用 Db::name() 会被补成 eb_msd_cate_migrate_map → 表不存在。
        $codeById = [];
        try {
            foreach (Db::table('msd_cate_migrate_map')->field('old_category_id,new_code')->select()->toArray() as $m) {
                $codeById[(int)$m['old_category_id']] = (string)$m['new_code'];
            }
        } catch (\Throwable $e) {
            $codeById = [];
        }
        $defs = [];
        try {
            foreach (Db::table('msd_cate_def')->field('code,parent_code,name,tier,status')->select()->toArray() as $d) {
                $defs[(string)$d['code']] = $d;
            }
        } catch (\Throwable $e) {
            $defs = [];
        }

        $byId = [];
        $children = [];
        foreach ($rows as $r) {
            $id = (int)$r['store_category_id'];
            $code = $codeById[$id] ?? '';
            $def = $code !== '' ? ($defs[$code] ?? null) : null;
            $node = [
                'id' => $id,
                'pid' => (int)$r['pid'],
                'name' => (string)$r['cate_name'],
                'level' => (int)$r['level'],
                'cate_code' => (string)$code,
                'cate_l1_code' => $def ? (string)($def['parent_code'] ?? '') : '',
                'cate_l1_name' => $def ? (string)($defs[(string)($def['parent_code'] ?? '')]['name'] ?? '') : '',
                'selectable' => ($def && (int)($def['tier'] ?? 0) === 2 && (int)($def['status'] ?? 0) === 1) ? 1 : 0,
                'disabled_reason' => '',
                'children' => [],
            ];
            if ((int)$r['level'] !== 2 && (int)$r['level'] !== 1) {
                // 根节点（level=0）不参与 selectable
            }
            if (!$node['selectable']) {
                $node['disabled_reason'] = ($def === null)
                    ? '该分类未接入商品分类 v3，暂不可选（请选二级分类）'
                    : '该分类不可作为商品分类（请选二级分类）';
            }
            $byId[$id] = $node;
            $children[(int)$r['pid']][] = $id;
        }
        // 组装树：pid=0 或父节点不存在的为根
        $build = function (int $id) use (&$build, &$byId, &$children): array {
            $node = $byId[$id];
            foreach ($children[$id] ?? [] as $cid) {
                if (isset($byId[$cid])) $node['children'][] = $build($cid);
            }
            return $node;
        };
        $roots = [];
        foreach ($byId as $id => $node) {
            $pid = (int)$node['pid'];
            if ($pid === 0 || !isset($byId[$pid])) {
                $roots[] = $build((int)$id);
            }
        }
        $selectable = 0;
        foreach ($byId as $n) {
            if (!empty($n['selectable'])) $selectable++;
        }
        return [
            'list' => $roots,
            'total_nodes' => count($byId),
            'selectable_nodes' => $selectable,
            'source' => 'eb_store_category（平台目录 mer_id=0 & is_show=1）',
            'code_source' => 'eb_msd_cate_migrate_map → msd_cate_def（商品分类 v3 二级编码）',
            'capability' => '选二级分类即同时写入 cate_id（平台类目）与 cate_code（v3 编码），保证 C 端分类页/商品列表都能取到',
            'as_of' => V6Support::nowString(),
            'mer_id' => $merId,
            // 2026-12-20 配送方式（老板 1+2+3）：新建商品的勾选默认值 = 按商户同城履约能力
            //   · 有同城履约能力 → [1,3]（到店自提 + 同城配送）
            //   · 否则           → [1,2]（到店自提 + 快递）
            // 发布页（ProductPublish.vue）新建态据此初始化勾选，避免「前端硬编码全选 3 种」。
            'delivery' => [
                'default_ways'       => MerchantLocalDeliveryService::defaultWays($merId),
                'default_way_text'   => MerchantLocalDeliveryService::text(MerchantLocalDeliveryService::defaultWayString($merId)),
                'has_local_delivery' => MerchantLocalDeliveryService::hasLocalCapability($merId) ? 1 : 0,
                'options'            => MerchantLocalDeliveryService::options(),
            ],
        ];
    }

    // ==================================================================
    // 内部：payload 归一
    // ==================================================================

    /**
     * 把 m6 契约归一成 MerchantProductRepository 认识的 CRMEB payload，并做「结构化 400」校验。
     * @return array{0:array,1:array}
     */
    /**
     * G5 权限（2026-12-20 定稿）：改供货价 = 改价权限 `product.price.edit`（复用现有价格权限，不新造 `merchant.product.price`）。
     *  · 店主/主账号（ctx.is_owner 或 level=0）恒定可；
     *  · 员工按 `ctx.perms` 判，缺码 → 403 COST_PERM_DENIED（fail-closed，不静默直改分润基数）；
     *  · 查看成本 `product.cost.view` 与"改供货价"解耦：看得到 ≠ 改得到。
     */
    private function assertCostPerm(array $ctx, array $identity): void
    {
        if (!empty($ctx['is_owner']) || (int)($identity['level'] ?? -1) === 0) {
            return;
        }
        try {
            $perm = app()->make(\app\common\services\v6\V6MerchantContextService::class);
            if ($perm->can($ctx, 'product.price.edit')) {
                return;
            }
        } catch (\Throwable $e) {
            // 判权服务不可用 → fail-closed（不放宽）
        }
        throw new V6WriteException(403, 'COST_PERM_DENIED',
            '没有改价权限（需要权限码 product.price.edit），不能修改供货价',
            ['missing' => 'product.price.edit']);
    }

    /**
     * 「全量保存 payload 里供货价是否真的改了」——只读判定，不修改 payload。
     * SKU 级：按位置对齐（编辑页位置稳定）；商品级：显式 cost 键且值不同。
     *
     * @return array 待审载荷（空数组 = 没改）
     */
    private function costChangedInPayload(array $repoPayload, array $before): array
    {
        $oldSkus = array_values((array)($before['skus'] ?? []));
        $attrValue = array_values((array)($repoPayload['attrValue'] ?? []));
        if ($attrValue && count($attrValue) !== count($oldSkus)) {
            // 规格结构变了：不在这里判（走下架重审），避免把新 SKU 的供货价配到旧 SKU
            return [];
        }
        $skuCost = [];
        foreach ($attrValue as $i => $row) {
            $old = round((float)($oldSkus[$i]['cost'] ?? 0), 2);
            $new = round((float)($row['cost'] ?? 0), 2);
            if (abs($new - $old) < 0.0001) continue;
            $skuCost[(string)($oldSkus[$i]['sku'] ?? '')] = $new;
        }
        $productCost = null;
        if (array_key_exists('cost', $repoPayload)) {
            $oldProduct = round((float)($before['product']['cost'] ?? 0), 2);
            $newProduct = round((float)$repoPayload['cost'], 2);
            if (abs($newProduct - $oldProduct) > 0.0001) $productCost = $newProduct;
        }
        if (!$skuCost && $productCost === null) {
            return [];
        }
        return ProductMaterialPendingService::normalizeCostPayload($productCost, $skuCost);
    }

    /**
     * 2026-12-20 P0：把「全量保存」payload 里的供货价拆到待审区。
     *
     * 背景：草稿/驳回态走全量保存（repo->updateProduct 直写主表 + SKU）。在售商品（如复审被驳回后
     * 仍在售）若从这个入口改供货价，会绕过审核直改分润基数 → 这里把新值摘出来、payload 写回旧值，
     * 审核通过后由 ProductMaterialPendingService::apply() 落新值。
     *
     * 口径：SKU 数量不变时按位置对齐（PC 编辑页位置稳定）；规格结构变更（增删规格）不在这里拆，
     * 仍走下架重审旧路径（见 05-历史空值与补录方案 §风险）。
     *
     * @return array{0:array,1:array} [改写后的 payload, 待审供货价载荷]
     */
    private function splitCostForPending(array $repoPayload, array $before): array
    {
        $oldSkus = array_values((array)($before['skus'] ?? []));
        $attrValue = array_values((array)($repoPayload['attrValue'] ?? []));
        $pendingSku = [];
        $changed = false;
        if ($attrValue && count($attrValue) !== count($oldSkus)) {
            // 规格结构变了：不在本函数内拆（避免把新 SKU 的供货价配到旧 SKU 上）
            return [$repoPayload, []];
        }
        foreach ($attrValue as $i => $row) {
            $old = round((float)($oldSkus[$i]['cost'] ?? 0), 2);
            $new = round((float)($row['cost'] ?? 0), 2);
            if (abs($new - $old) < 0.0001) continue;
            // 2026-12-31：待审键 = 保存后的规格展示名（buildProductPayload 已按 setAttrValue 同口径算好：
            // 自填名 clean，未填用规格值组合）；改名时旧键会失配 → apply() 找不到规格而阻断通过。空则回落旧名/unique/value_id
            $newName = is_scalar($row['sku'] ?? null) ? trim((string)$row['sku']) : '';
            if ($newName === '') $newName = trim((string)($oldSkus[$i]['sku'] ?? ''));
            if ($newName === '') $newName = trim((string)($row['unique'] ?? ($oldSkus[$i]['unique'] ?? '')));
            if ($newName === '') $newName = (string)($row['value_id'] ?? ($oldSkus[$i]['value_id'] ?? ''));
            $pendingSku[$newName] = $new;
            $repoPayload['attrValue'][$i]['cost'] = $old;
            $changed = true;
        }
        $oldProduct = round((float)($before['product']['cost'] ?? 0), 2);
        $newProduct = round((float)($repoPayload['cost'] ?? $oldProduct), 2);
        $productPending = null;
        if (abs($newProduct - $oldProduct) > 0.0001) {
            $productPending = $newProduct;
            $repoPayload['cost'] = $oldProduct;
            $changed = true;
        }
        if (!$changed) {
            return [$repoPayload, []];
        }
        $pending = ProductMaterialPendingService::normalizeCostPayload($productPending, $pendingSku);
        if (!$pending) {
            return [$repoPayload, []];
        }
        return [$repoPayload, $pending];
    }

    private function buildProductPayload(array $payload, int $merId, int $productId, string $saveType): array
    {
        $errors = [];
        // G6（2026-12-20 新增口径）：存量商品（$productId>0）允许「只改售价/库存」而不因供货价为空被拦，
        // 但**提交了 cost 值**就必须 >0；新建（$productId=0）仍必填 >0。缺省时保留库里旧值（不写 0）。
        $oldSkuCosts = [];
        $oldProductCost = 0.0;
        $missingCost = false;
        if ($productId > 0) {
            $oldSkuCosts = Db::name('store_product_attr_value')->where('product_id', $productId)
                ->order('value_id asc')->column('cost');
            $oldProductCost = round((float)(Db::name('store_product')->where('product_id', $productId)->value('cost') ?? 0), 2);
        }
        // 商品名（用户填的）单独一个变量：2026-12-24 P0 修复 —— 原变量 $name 在规格行循环里被规格名覆盖，
        // 导致 store_name 落库成最后一行规格名。此处固定为 $productName，规格名用 $skuName。
        $productName = trim((string)($payload['store_name'] ?? ''));
        if ($productName === '') $errors[] = ['field' => 'store_name', 'name' => '商品名称'];
        if (V6WriteSupport::cut($productName, 128) !== $productName) $errors[] = ['field' => 'store_name', 'name' => '商品名称不能超过 128 字'];

        $cateId = (int)($payload['cate_id'] ?? 0);
        if ($cateId <= 0) $errors[] = ['field' => 'cate_id', 'name' => '商品分类'];
        $image = trim((string)($payload['image'] ?? ''));
        if ($image === '') $errors[] = ['field' => 'image', 'name' => '商品主图'];
        if ($image !== '' && !preg_match('#^(https?://|/)#i', $image)) $errors[] = ['field' => 'image', 'name' => '主图地址必须是 http(s) 或站内路径'];

        // 类目解析（cate_id → cate_code）
        $cate = $cateId > 0 ? $this->resolveCate($cateId) : null;
        if ($cateId > 0 && !$cate) $errors[] = ['field' => 'cate_id', 'name' => '分类不存在或已停用'];

        // 规格
        $attrs = $this->listOf($payload['attrs'] ?? []);
        $skusIn = $this->listOf($payload['skus'] ?? []);
        $specType = $attrs ? 1 : 0;
        $attr = [];
        foreach ($attrs as $i => $a) {
            $attrName = trim((string)($a['name'] ?? $a['attr_name'] ?? ''));
            $vals = $this->listOf($a['values'] ?? []);
            $vals = array_values(array_filter(array_map(static fn($v) => trim((string)(is_array($v) ? ($v['value'] ?? '') : $v)), $vals), static fn($v) => $v !== ''));
            if ($attrName === '' || !$vals) {
                $errors[] = ['field' => 'attrs[' . $i . ']', 'name' => '规格名称/规格值不能为空'];
                continue;
            }
            $attr[] = ['value' => $attrName, 'detail' => array_map(static fn($v) => ['value' => $v], $vals)];
        }

        $attrValue = [];
        $priceList = [];
        $stockSum = 0;
        $costList = [];
        // ---- 2026-12-23 B1：每个规格自己的售卖单位 / 包装规格；2026-12-24 起两列每行必填 ----
        // 商品级售卖单位（eb_store_product.unit_name）：取首行/顶层，缺省仍默认「件」。
        // 它只作商品级镜像，不再用来给空的 skus[].unit 兜底（空值在下面按行报 400）。
        $unitNameTop = trim((string)($payload['unit'] ?? $payload['unit_name'] ?? ''));
        if ($unitNameTop === '') $unitNameTop = '件';
        // 规格级 unit / box_spec 两列只有 DDL 上过才写（未上时读侧回退商品级，接口不会 500）
        $unitColsReady = SkuUnitService::available();
        // 2026-12-23 B1：规格名放开自由命名 —— 各行的规格名（显示名）收在这里，逐行校验空/控制字符/超长/重名。
        // 单维度时它同时就是规格树里的值标签；多维度时只当显示名，规格值组合逻辑不动。
        $rowNames = [];
        $rowNameErrors = [];
        if ($specType === 1) {
            if (!$skusIn) {
                $errors[] = ['field' => 'skus', 'name' => '多规格商品必须至少提交 1 个规格组合'];
            }
            foreach ($skusIn as $i => $s) {
                $detail = $this->listOf($s['detail'] ?? []);
                $detail = array_values(array_map(static fn($v) => trim((string)(is_array($v) ? ($v['value'] ?? '') : $v)), $detail));
                // 规格名：显式传了就用传的（自由命名），没传就沿用规格值拼串（老端/老页面的行为）
                $nameRaw = $s['sku'] ?? null;
                if (is_array($nameRaw) || is_object($nameRaw)) $nameRaw = '';
                $nameIn = trim((string)$nameRaw);
                $skuName = $nameIn;
                if ($nameIn !== '') {
                    $bad = SkuNameService::problem($nameIn);
                    if ($bad !== null) {
                        $rowNameErrors[] = ['field' => 'skus[' . $i . '].sku',
                            'name' => SkuNameService::message($bad, SkuNameService::rowLabel($i))];
                    }
                    $skuName = SkuNameService::clean($nameIn);
                }
                if (!$detail && $skuName === '') {
                    $errors[] = ['field' => 'skus[' . $i . '].detail', 'name' => SkuNameService::rowLabel($i) . '规格不能为空'];
                    $rowNames[$i] = '';
                    continue;
                }
                // 单维度「规格」：值标签就是各行名称 —— 让 eb_store_product_attr.attr_values、
                // attr_result 的值标签、attr_value.sku 三处口径一致，C 端选项上显示的就是这个名字。
                if (count($attr) === 1 && $skuName !== '') {
                    $detail = [$skuName];
                }
                if (!$detail) {
                    $errors[] = ['field' => 'skus[' . $i . '].detail', 'name' => SkuNameService::rowLabel($i) . '规格组合不能为空'];
                    $rowNames[$i] = $skuName;
                    continue;
                }
                $rowNames[$i] = $skuName !== '' ? $skuName : implode(',', $detail);
                $price = $this->numOrNull($s['price'] ?? null);
                $stock = $this->intOrNull($s['stock'] ?? null);
                $cost = $this->numOrNull($s['cost'] ?? null);
                if ($price === null || $price <= 0) $errors[] = ['field' => 'skus[' . $i . '].price', 'name' => '规格售价必须大于 0'];
                if ($stock === null || $stock < 0) $errors[] = ['field' => 'skus[' . $i . '].stock', 'name' => '规格库存不能为空且不能为负'];
                // 2026-12-20 P0 + G6：新建必填 >0；存量未提交该键 → 保留旧值（旧值为空则仅提示补录，不拦保存）
                if ($cost === null || $cost <= 0) {
                    if ($productId > 0 && !array_key_exists('cost', $s)) {
                        $cost = round((float)($oldSkuCosts[$i] ?? 0), 2);
                        if ($cost <= 0) $missingCost = true;
                    } else {
                        $errors[] = ['field' => 'skus[' . $i . '].cost',
                            'name' => '规格「' . ($rowNames[$i] ?? SkuNameService::rowLabel($i)) . '」请填写供货价（必须大于 0 元）'];
                        $cost = 0.0;
                    }
                }
                if ($price !== null) $priceList[] = $price;
                if ($cost !== null) $costList[] = $cost;
                if ($stock !== null) $stockSum += $stock;
                // 售卖单位 / 包装规格：本次提交的每一行必填（只校验本次 payload，不再用商品级/库中旧值掩盖空值）。
                // 清洗后为空（含未传、纯空白、非标量）→ 指明第几行；超长仍沿用原有长度校验。
                $unitIn = SkuUnitService::clean($s['unit'] ?? '', SkuUnitService::UNIT_MAX);
                $boxIn = SkuUnitService::clean($s['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX);
                if ($unitIn === '') {
                    $errors[] = ['field' => 'skus[' . $i . '].unit',
                        'name' => SkuNameService::rowLabel($i) . '售卖单位不能为空'];
                } elseif (SkuUnitService::tooLong($s['unit'], SkuUnitService::UNIT_MAX)) {
                    $errors[] = ['field' => 'skus[' . $i . '].unit',
                        'name' => '售卖单位不能超过 ' . SkuUnitService::UNIT_MAX . ' 个字符（' . SkuNameService::rowLabel($i) . '）'];
                }
                if ($boxIn === '') {
                    $errors[] = ['field' => 'skus[' . $i . '].box_spec',
                        'name' => SkuNameService::rowLabel($i) . '包装规格不能为空'];
                } elseif (SkuUnitService::tooLong($s['box_spec'], SkuUnitService::BOX_SPEC_MAX)) {
                    $errors[] = ['field' => 'skus[' . $i . '].box_spec',
                        'name' => '包装规格不能超过 ' . SkuUnitService::BOX_SPEC_MAX . ' 个字符（' . SkuNameService::rowLabel($i) . '）'];
                }
                $skuRow = [
                    'detail' => $detail,
                    'price' => (float)$price,
                    'ot_price' => (float)($this->numOrNull($s['ot_price'] ?? null) ?? $price),
                    'cost' => (float)$cost,
                    'stock' => (int)$stock,
                    'is_show' => 1,
                    'is_default_select' => $i === 0 ? 1 : 0,
                    'image' => trim((string)($s['image'] ?? '')),
                    'bar_code' => trim((string)($s['bar_code'] ?? '')),
                    // 规格显示名（自由命名）；空则下游按规格值拼串落库
                    'sku' => $rowNames[$i],
                    // 带上库里的 value_id：setAttrValue 用它把历史 unique 沿下来 → 改名不动身份
                    'value_id' => (int)($s['value_id'] ?? 0),
                ];
                if ($unitColsReady) {
                    // 上面已校验非空；空值会在函数末尾随 $errors 一起抛 400，不会走到落库
                    $skuRow['unit'] = $unitIn;
                    $skuRow['box_spec'] = $boxIn;
                }
                $attrValue[] = $skuRow;
            }
            // 规格名本身不合规（空/控制字符/逗号/超长）：单独报 400，话术里带「第 N 行」
            if ($rowNameErrors) {
                throw new V6WriteException(400, 'SKU_NAME_INVALID',
                    implode('；', array_map(static fn($e) => $e['name'], $rowNameErrors)),
                    ['field' => 'skus.sku', 'errors' => $rowNameErrors]);
            }
            // 同商品内不得重名 —— 重名会让买家点规格时选到另一条，必须 fail-closed 并指认冲突行
            $dups = SkuNameService::duplicates(array_values($rowNames));
            if ($dups) {
                $conflicts = [];
                foreach ($dups as $dup) {
                    [$nm, $idx] = $dup;
                    $lines = array_map(static fn($i) => SkuNameService::rowLabel((int)$i), $idx);
                    $conflicts[] = ['sku' => (string)$nm, 'rows' => $lines];
                }
                throw new V6WriteException(400, 'SKU_NAME_DUPLICATE',
                    '规格名不能重复：' . SkuNameService::duplicateMessage($dups),
                    ['field' => 'skus.sku', 'conflicts' => $conflicts]);
            }
            if (!$rowNameErrors && !$errors && count($attr) === 1) {
                // 单维度：规格树的值标签跟各行名称对齐（attr_values 落库、C 端选项文案都取这里）
                $labels = [];
                foreach ($attrValue as $row) {
                    $v = (string)($row['detail'][0] ?? '');
                    if ($v !== '') $labels[] = $v;
                }
                if ($labels) {
                    $attr[0]['detail'] = array_map(static fn($v) => ['value' => $v], array_values(array_unique($labels)));
                }
            }
        } else {
            // 单规格：attrs 为空 → attrValue 恰好 1 条（checkParams 硬约束）
            $price = $this->numOrNull($payload['price'] ?? null);
            $stock = $this->intOrNull($payload['stock'] ?? null);
            $cost = $this->numOrNull($payload['cost'] ?? null);
            if ($price === null || $price <= 0) $errors[] = ['field' => 'price', 'name' => '售价必须大于 0'];
            if ($stock === null || $stock < 0) $errors[] = ['field' => 'stock', 'name' => '库存不能为空且不能为负'];
            // 2026-12-20 P0 + G6：新建必填 >0；存量未提交 cost → 保留旧值（旧值为空则仅提示补录，不拦保存）
            if ($cost === null || $cost <= 0) {
                if ($productId > 0 && !array_key_exists('cost', $payload)) {
                    $cost = $oldProductCost;
                    if ($cost <= 0) $missingCost = true;
                } else {
                    $errors[] = ['field' => 'cost', 'name' => '请填写供货价（必须大于 0 元）'];
                    $cost = 0.0;
                }
            }
            if ($price !== null) $priceList[] = $price;
            // 单规格：规格名称可自由命名（老端不传 → 保持空串，与现状一致）；
            // 售卖单位 / 包装规格取首条 skus[]，未传则用商品级值。
            $singleIn = is_array($skusIn[0] ?? null) ? $skusIn[0] : [];
            $singleName = '';
            if (array_key_exists('sku', $singleIn)) {
                $singleRaw = $singleIn['sku'];
                if (is_array($singleRaw) || is_object($singleRaw)) $singleRaw = '';
                $singleRaw = trim((string)$singleRaw);
                if ($singleRaw !== '') {
                    $bad = SkuNameService::problem($singleRaw);
                    if ($bad !== null) {
                        throw new V6WriteException(400, 'SKU_NAME_INVALID',
                            SkuNameService::message($bad, '单规格'), ['field' => 'skus[0].sku']);
                    }
                    $singleName = SkuNameService::clean($singleRaw);
                }
            }
            // 售卖单位 / 包装规格：单规格同样只校验本次提交的 skus[0]，缺项/空串 → 第 1 行。
            $singleUnitIn = SkuUnitService::clean($singleIn['unit'] ?? '', SkuUnitService::UNIT_MAX);
            $singleBoxIn = SkuUnitService::clean($singleIn['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX);
            if ($singleUnitIn === '') {
                $errors[] = ['field' => 'skus[0].unit', 'name' => '第 1 行售卖单位不能为空'];
            } elseif (SkuUnitService::tooLong($singleIn['unit'], SkuUnitService::UNIT_MAX)) {
                $errors[] = ['field' => 'skus[0].unit', 'name' => '售卖单位不能超过 ' . SkuUnitService::UNIT_MAX . ' 个字符'];
            }
            if ($singleBoxIn === '') {
                $errors[] = ['field' => 'skus[0].box_spec', 'name' => '第 1 行包装规格不能为空'];
            } elseif (SkuUnitService::tooLong($singleIn['box_spec'], SkuUnitService::BOX_SPEC_MAX)) {
                $errors[] = ['field' => 'skus[0].box_spec', 'name' => '包装规格不能超过 ' . SkuUnitService::BOX_SPEC_MAX . ' 个字符'];
            }
            // 单规格图与多规格同口径：接受调用方显式传入，校验后落库；空串保持历史兼容
            $singleImage = ProductPublishGuardService::normalizeImageValue($singleIn['image'] ?? '');
            if (mb_strlen($singleImage) > 128) {
                $errors[] = ['field' => 'skus[0].image', 'name' => '规格图片地址不能超过 128 个字符'];
            } elseif ($singleImage !== '' && !preg_match('#^(https?://|/)#i', $singleImage)) {
                $errors[] = ['field' => 'skus[0].image', 'name' => '规格图片地址必须是 http(s) 或站内路径'];
            }
            $skuRow = [
                'detail' => [],
                'price' => (float)$price,
                'ot_price' => (float)($this->numOrNull($payload['ot_price'] ?? null) ?? $price),
                'cost' => (float)$cost,
                'stock' => (int)$stock,
                'is_show' => 1,
                'is_default_select' => 1,
                'image' => $singleImage,
                'bar_code' => trim((string)($payload['bar_code'] ?? '')),
                'value_id' => (int)($singleIn['value_id'] ?? 0),
            ];
            if ($singleName !== '') $skuRow['sku'] = $singleName;
            if ($unitColsReady) {
                // 上面已校验非空；空值会在函数末尾随 $errors 一起抛 400，不会走到落库
                $skuRow['unit'] = $singleUnitIn;
                $skuRow['box_spec'] = $singleBoxIn;
            }
            $attrValue[] = $skuRow;
            $stockSum = (int)$stock;
            $costList[] = (float)$cost;
        }

        // 2026-12-23 老板拍板取消多档位价：不再解析、不再落 eb_product_tier_price。
        // 老客户端/旧后台仍会传 tiers（或 tier_prices），一律忽略、不报错，并在响应里回 filter_ignored。
        $ignored = $this->ignoredTierFields($payload);

        // 合规（未传的键不写库，避免清空已有值；提交审核时另有必填闸门）
        $compliance = [];
        $compIn = is_array($payload['compliance'] ?? null) ? $payload['compliance'] : [];
        $aliases = [
            'sc_no' => 'license_no', 'sc_license' => 'license_no',
            'shelf_life' => 'shelf_life', 'net_weight' => 'net_content',
            'executive_standard' => 'exec_standard',
            'storage' => 'storage', 'storage_temp' => 'storage',
            'packshot' => 'packaging_image', 'packaging_image' => 'packaging_image',
        ];
        foreach ($compIn as $k => $v) {
            $key = $aliases[(string)$k] ?? (string)$k;
            if (!isset(self::COMPLIANCE_COLUMN[$key])) continue;
            if ($key === 'is_import') {
                $compliance['is_import'] = ((int)$v === 1) ? 1 : 0;
                continue;
            }
            $compliance[$key] = trim((string)$v);
        }
        // 顶层便利键（老板口径 6 项）
        // 2026-12-23 B1：加入 box_spec —— 前端把「每件内装数/包装规格」放在顶层（与 compliance 同级），
        // 原先不在这一组里会被静默丢弃，导致 eb_meishida_product_ext.box_spec 在 m6 通道永远存不上。
        foreach (['producer', 'sc_no', 'net_content', 'shelf_life', 'exec_standard', 'origin', 'packshot', 'storage_temp', 'box_spec'] as $k) {
            if (!array_key_exists($k, $payload)) continue;
            $key = $aliases[$k] ?? $k;
            if ($key === 'packaging_image') {
                if (!isset($compliance['packaging_image'])) $compliance['packaging_image'] = trim((string)$payload[$k]);
                continue;
            }
            if ($key === 'license_no' && isset($compliance['license_no'])) continue;
            if (!isset($compliance[$key])) $compliance[$key] = trim((string)$payload[$k]);
        }
        // 品牌 → frozen_attrs.brand_name（ext 列；store_product.brand_id 是平台品牌表，不用前端自由文本）
        $frozen = [];
        $brand = trim((string)($payload['brand'] ?? ''));
        if ($brand !== '') $frozen['brand_name'] = $brand;

        // 2026-12-19 商品文案 5 段（与小程序同字段名/同长度/同转义规则）
        // 只在「调用方显式提交了该键」时才透传 —— MerchantProductRepository 内部按 array_key_exists 判断，
        // 未提交 = 保留库里原值（编辑其它字段不会清空详情/文案）；提交空串 = 显式清空。
        $copyContent = null;
        if (array_key_exists('content_text', $payload)) {
            $copyContent = $this->normalizeContentTextIn((string)$payload['content_text']);
            if (mb_strlen($copyContent) > self::CONTENT_MAX) {
                $errors[] = ['field' => 'content_text', 'name' => '商品详情不能超过 ' . self::CONTENT_MAX . ' 字'];
            }
        }
        $copyParams = null;
        if (array_key_exists('product_params', $payload)) {
            $copyParams = $this->normalizeProductParamsIn($payload['product_params'], $errors);
        }

        if ($errors) {
            throw new V6WriteException(400, 'PARAM_INVALID', '参数校验未通过：'
                . implode('；', array_map(static fn($e) => $e['name'] . '（' . $e['field'] . '）', $errors)),
                ['missing' => $errors]);
        }

        $slider = V6Support::images($payload['slider_images'] ?? $payload['slider_image'] ?? []);
        // 注意：delivery_ways 是数组，只能交给 normalizeDeliveryWay() 归一，禁止 (string) 强转
        // 2026-12-20 老板口径（配送方式 1+2+3）：
        //   · 归一化唯一真源 = self::normalizeDeliveryWay()（非法值 400，不再静默丢弃）；
        //   · 新建（$productId<=0）不传配送方式 → 按「商户类型」取默认：有同城履约能力 [1,3]，否则 [1,2]；
        //   · 编辑（$productId>0）不传 → 保留库里现值（绝不因为"没传"把已有配送方式清掉）。
        $deliveryWay = self::normalizeDeliveryWay($payload['delivery_ways'] ?? $payload['delivery_way'] ?? null);
        if ($deliveryWay === '') {
            if ($productId > 0) {
                $deliveryWay = trim((string)(Db::name('store_product')->where('product_id', $productId)->value('delivery_way') ?? ''));
            }
            if ($deliveryWay === '') {
                $deliveryWay = MerchantLocalDeliveryService::defaultWayString($merId);
            }
        }

        $repo = [
            'store_name' => $productName,
            'store_info' => trim((string)($payload['subtitle'] ?? $payload['store_info'] ?? '')),
            'keyword' => trim((string)($payload['keyword'] ?? '')),
            'cate_id' => $cateId,
            'cate_code' => $cate['code'],
            'cate_l1_code' => $cate['l1'],
            'image' => $image,
            'slider_image' => $slider,
            'unit_name' => $unitNameTop,
            'spec_type' => $specType,
            'attr' => $attr,
            'attrValue' => $attrValue,
            'delivery_way' => $deliveryWay,
            'delivery_free' => 1,
            'is_show' => 0,
            'type' => 0,
            'pay_limit' => 0,
            'once_min_count' => 1,
            'is_price_negotiable' => 0,
            'bar_code' => trim((string)($payload['bar_code'] ?? '')),
        ];
        // 2026-12-19 商品文案 5 段：交给仓储同一条写入路径（详情 → content 表段落 HTML；3 参数 → ext 三列）
        if ($copyContent !== null) $repo['content_text'] = $copyContent;
        if ($copyParams !== null) $repo['product_params'] = $copyParams;
        if ($compliance) $repo['compliance'] = $compliance;
        if ($frozen) $repo['frozen_attrs'] = $frozen;
        // 与小程序同源：先按 ProductRepository::CREATE_PARAMS 补齐默认键。
        // 缺这些键会在 ProductRepository::checkParams()（如 $data['brand_id']、$data['is_good']）报 Undefined array key，
        // 小程序端是通过 `$this->request->params(CREATE_PARAMS)` 自动补齐的，这里必须同口径补齐。
        $repo = $this->withCreateDefaults($repo);

        $meta = [
            'spec_type' => $specType,
            'sku_count' => count($attrValue),
            'tier_count' => 0,
            // 2026-12-23 取消多档位价：本次被忽略的档位参数（老客户端仍会传），空数组=没有可忽略项
            'filter_ignored' => $ignored,
            'cate_code' => $cate['code'],
            'delivery_way' => $deliveryWay,
            'save_type' => $saveType,
            // G6：存量商品缺供货价时允许保存，但回执要提示补录（补录将进入平台审核）
            'missing_cost' => $missingCost ? 1 : 0,
        ];
        return [$repo, $meta];
    }

    /**
     * 商品详情纯文本归一：统一换行 / 逐行去首尾空白 / 丢空行。
     * 与 MerchantProductRepository::trimContentLines() 逐字同规则（长度校验在调用处做，便于返回结构化 missing）。
     */
    private function normalizeContentTextIn(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line !== '') $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /**
     * 3 个单品参数归一 + 长度校验（各 ≤200 字，与 MerchantProductRepository::saveProductParams() 同口径）。
     * 只收调用方显式提交的键；没有任何键 → null（= 未提交，保留库里原值）。
     * @param mixed $raw 支持数组 / JSON 字符串
     * @param array $errors 收集结构化校验错误（field 名与小程序一致：product_params.advantage 等）
     */
    private function normalizeProductParamsIn($raw, array &$errors): ?array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) return null;
        $labels = ['advantage' => '产品优势', 'fit_store' => '适合门店', 'recommend' => '推荐做法'];
        $out = [];
        foreach ($labels as $k => $label) {
            if (!array_key_exists($k, $raw)) continue;
            $v = trim((string)$raw[$k]);
            if (mb_strlen($v) > 200) {
                $errors[] = ['field' => 'product_params.' . $k, 'name' => $label . '不能超过 200 个字'];
                continue;
            }
            $out[$k] = $v;
        }
        return $out ?: null;
    }

    /**
     * 按 CRMEB ProductRepository::CREATE_PARAMS 补齐默认键（与小程序 controller 的 `params(CREATE_PARAMS)` 同口径）。
     * 纯补键：已有值一律保留，不覆盖业务字段。
     */
    private function withCreateDefaults(array $repo): array
    {
        try {
            $const = \app\common\repositories\store\product\ProductRepository::CREATE_PARAMS;
        } catch (\Throwable $e) {
            $const = [];
        }
        $defaults = [];
        foreach ((array)$const as $item) {
            if (is_string($item)) {
                $defaults[$item] = null;
            } elseif (is_array($item) && isset($item[0])) {
                $defaults[(string)$item[0]] = $item[1] ?? null;
            }
        }
        // 常用键兜底（常量缺失时也不能崩）
        $defaults += [
            'brand_id' => 0, 'guarantee_template_id' => 0, 'integral_rate' => 0, 'is_good' => 0,
            'refund_switch' => 1, 'product_type' => 0, 'svip_price' => 0, 'svip_price_type' => 0,
            'member_price_setting' => 0, 'mer_form_id' => 0, 'sort' => 0, 'rank' => 0,
            'param_temp_id' => 0, 'custom_temp_id' => '', 'extend' => '', 'bar_code_number' => '',
            'once_max_count' => 0, 'good_ids' => '', 'give_coupon_ids' => [],
        ];
        return array_merge($defaults, $repo);
    }

    /** cate_id → ['code'=>v3二级编码, 'l1'=>v3一级编码]；取不到则 null（400 由调用方给） */
    private function resolveCate(int $cateId): ?array
    {
        $exists = Db::name('store_category')->where('store_category_id', $cateId)->where('is_show', 1)->value('store_category_id');
        if (!$exists) return null;
        $code = '';
        try {
            // msd_* 表无 eb_ 前缀 → 用 Db::table（详见 categoryTree 同一注释）
            $code = (string)(Db::table('msd_cate_migrate_map')->where('old_category_id', $cateId)->value('new_code') ?? '');
        } catch (\Throwable $e) {
            $code = '';
        }
        if ($code === '') return null; // 不能落到二级 v3 编码 → 拒绝（否则 C 端分类页取不到）
        try {
            $def = Db::table('msd_cate_def')->where('code', $code)->where('tier', 2)->find();
        } catch (\Throwable $e) {
            $def = null;
        }
        if (!$def || (int)($def['status'] ?? 0) !== 1) return null;
        return ['code' => (string)$def['code'], 'l1' => (string)($def['parent_code'] ?? '')];
    }

    // ==================================================================
    // 内部：回读 / 查询
    // ==================================================================

    /**
     * 回读商品真实状态（越权防线在这里再收一次：product.mer_id 必须等于 token mer_id）。
     * @throws V6WriteException 404 / 403
     */
    public function readBack(int $merId, int $productId): array
    {
        $p = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $productId]);
        }
        if ((int)$p['mer_id'] !== $merId) {
            throw new V6WriteException(403, 'TENANT_MISMATCH', '无权操作其它品牌的商品', [
                'missing' => 'mer.scope',
                'product_id' => $productId,
            ]);
        }
        $ext = $this->extRow($productId);
        $unitColsReady = SkuUnitService::available();
        $skus = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->field('value_id,sku,unique,detail,price,cost,ot_price,stock,sales,image,bar_code,is_show' . ($unitColsReady ? ',unit,box_spec' : ''))
            ->order('value_id', 'asc')->select()->toArray();
        // SKU 自己没填单位/包装规格时回退商品级（口径唯一实现见 SkuUnitService）
        $unitDefaults = [
            'unit' => (string)($p['unit_name'] ?? ''),
            'box_spec' => (string)($ext['box_spec'] ?? ''),
        ];
        // 2026-12-23 取消多档位价：回读不再查 eb_product_tier_price（历史数据保留归档）
        $tiers = [];

        $cates = $this->cateNames([(int)$p['cate_id']]);
        $status = (int)($ext['audit_status'] ?? self::AUDIT_DRAFT);

        return [
            'product' => [
                'product_id' => (int)$p['product_id'],
                'mer_id' => (int)$p['mer_id'],
                'store_name' => (string)$p['store_name'],
                'store_info' => (string)($p['store_info'] ?? ''),
                'keyword' => (string)($p['keyword'] ?? ''),
                'bar_code' => (string)($p['bar_code'] ?? ''),
                'cate_id' => (int)$p['cate_id'],
                'cate_code' => (string)($p['cate_code'] ?? ''),
                'cate_name' => $cates[(int)$p['cate_id']] ?? null,
                'unit_name' => (string)($p['unit_name'] ?? ''),
                'price' => V6Support::moneyOrNull($p['price']),
                'cost' => V6Support::moneyOrNull($p['cost']),
                'stock' => (int)$p['stock'],
                'spec_type' => (int)$p['spec_type'],
                'is_show' => (int)$p['is_show'],
                'status' => (int)$p['status'],
                'image' => (string)$p['image'],
                'slider_images' => V6Support::images($p['slider_image'] ?? ''),
                'delivery_way' => (string)($p['delivery_way'] ?? ''),
                'create_time' => (string)($p['create_time'] ?? ''),
            ],
            'ext' => $ext,
            'audit_status' => $status,
            'skus' => array_map(static fn($s) => [
                'value_id' => (int)$s['value_id'],
                'sku' => (string)$s['sku'],
                'unique' => (string)$s['unique'],
                'price' => V6Support::moneyOrNull($s['price']),
                'cost' => V6Support::moneyOrNull($s['cost']),
                'stock' => (int)$s['stock'],
                'is_show' => (int)$s['is_show'],
                'unit' => SkuUnitService::unitOf($s, $unitDefaults['unit']),
                'box_spec' => SkuUnitService::boxSpecOf($s, $unitDefaults['box_spec']),
            ], $skus),
            'sku_count' => count($skus),
            'tiers' => array_map(static fn($t) => [
                'min_qty' => (int)$t['min_qty'],
                'price' => V6Support::moneyOrNull($t['price']),
                'sku_unique' => (string)$t['attr_unique'],
            ], $tiers),
            'tier_count' => count($tiers),
        ];
    }

    private function extRow(int $productId): array
    {
        $row = Db::name('meishida_product_ext')->where('product_id', $productId)->find();
        return is_array($row) ? $row : [];
    }

    /**
     * 合规缺项（结构化）：返回 [{field, name}]；必填=保质期/储存温度 + 进口条件项（2026-12-23 老板最终口径）。
     * 只做「前置友好提示」，最终仍由 ProductPublishGuardService / publish() 兜底（口径同源 = ProductSchemaService）。
     */
    public function complianceMissing(array $ext): array
    {
        $out = [];
        foreach (self::COMPLIANCE_REQUIRED as $field => $name) {
            $col = self::COMPLIANCE_COLUMN[$field] ?? $field;
            $v = trim((string)($ext[$col] ?? ''));
            if ($v === '') $out[] = ['field' => $field, 'name' => $name];
        }
        if ((int)($ext['is_import'] ?? 0) === 1 && trim((string)($ext['import_docs'] ?? '')) === '') {
            $out[] = ['field' => 'import_docs', 'name' => '进口单证（进口商品必填）'];
        }
        return $out;
    }

    /** 批量类目名（平台目录 + 商户自有目录都查，口径与 m6 列表一致） */
    private function cateNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $out = [];
        foreach (Db::name('store_category')->whereIn('store_category_id', $ids)
                     ->field('store_category_id,cate_name')->select()->toArray() as $r) {
            $out[(int)$r['store_category_id']] = (string)$r['cate_name'];
        }
        return $out;
    }


    // ==================================================================
    // 内部：小工具
    // ==================================================================

    /**
     * 解析本次写操作的身份（P0-20261219 修复核心）。
     *
     * 返回 ['uid'=>int,'identity_source'=>'user'|'admin','merchant_admin_id'=>int,'level'=>int,'is_owner'=>bool]
     *  - uid>0：原有身份链（uid + eb_meishida_merchant_staff）完全不变，identity_source=user；
     *  - uid=0：仅当 token 上下文可信（ok）、merchant_admin_id>0、level===0（店主主账号）、
     *           token mer_id 与本次操作 merId 一致时放行，identity_source=admin（不建 uid、不改数据）；
     *  - 其余一律 403 MISSING_MERCHANT_IDENTITY（fail-closed：子账号 uid=0 / 跨店 / 上下文缺失都不放宽）。
     */
    private function identityOf(array $ctx, int $merId): array
    {
        $admin = (array)($ctx['admin'] ?? []);
        $adminId = (int)($admin['merchant_admin_id'] ?? 0);
        $uid = (int)($ctx['uid'] ?? 0);
        if ($uid > 0) {
            return [
                'uid' => $uid,
                'identity_source' => 'user',
                'merchant_admin_id' => $adminId,
                'level' => (int)($admin['level'] ?? -1),
                'is_owner' => !empty($ctx['is_owner']),
            ];
        }
        $level = (int)($admin['level'] ?? -1);
        $ctxMerId = (int)($ctx['mer_id'] ?? 0);
        // 店主主账号（level=0）：只在 token 自洽时按 admin 身份放行；mer_id 必须与本次操作门店一致（防串店）
        if (!empty($ctx['ok']) && $adminId > 0 && $level === 0 && $ctxMerId > 0 && $ctxMerId === $merId) {
            return [
                'uid' => 0,
                'identity_source' => 'admin',
                'merchant_admin_id' => $adminId,
                'level' => 0,
                'is_owner' => true,
            ];
        }
        throw new V6WriteException(403, 'MISSING_MERCHANT_IDENTITY',
            '当前品牌账号未绑定用户身份，无法发布商品（请用店主账号登录）', ['missing' => 'uid']);
    }

    /**
     * 按身份取商品仓储：
     *  - uid>0 → 原 MerchantProductRepository（uid + staff 校验原样）；
     *  - uid=0 店主主账号 → V6OwnerMerchantProductRepository（显式 owner 适配，仅本服务可实例化；
     *    基类 staff() 不放开，其它调用方 fail-closed 行为不变）。
     */
    private function repoFor(array $identity, int $merId): MerchantProductRepository
    {
        if ((int)$identity['uid'] > 0) {
            return app()->make(MerchantProductRepository::class);
        }
        $repo = new V6OwnerMerchantProductRepository();
        $repo->bindOwner((int)$identity['merchant_admin_id'], $merId);
        return $repo;
    }

    /** 响应里的操作人快照（追加 operator_type / identity_source，不改既有字段语义） */
    private function operatorOut(array $operator, array $identity): array
    {
        return [
            'operator_type' => (string)($operator['type'] ?? ''),
            'merchant_admin_id' => (int)$identity['merchant_admin_id'],
            'account' => (string)($operator['account'] ?? ''),
            'identity_source' => (string)$identity['identity_source'],
        ];
    }

    /** 审计 remark 后缀：uid 未绑定的店主主账号也写明身份来源（审计行 admin_id 列即 merchant_admin_id） */
    private function identityRemark(array $identity): string
    {
        if ((string)$identity['identity_source'] !== 'admin') return '';
        return '｜身份=店主主账号(uid未绑定,merchant_admin_id=' . (int)$identity['merchant_admin_id'] . ')';
    }

    /** 请求体带 mer_id 且与 token 不一致 → 403（跨店写） */
    private function assertTenant(array $payload, int $merId): void
    {
        if (!array_key_exists('mer_id', $payload)) return;
        $bodyMer = (int)$payload['mer_id'];
        if ($bodyMer > 0 && $bodyMer !== $merId) {
            throw new V6WriteException(403, 'TENANT_MISMATCH', '无权在其它品牌名下操作商品', [
                'missing' => 'mer.scope',
            ]);
        }
    }

    /**
     * F-1（2026-12-20 修复）写路径门店归属收敛。返回本次写操作唯一可信的 mer_id。
     *
     * 规则（fail-closed，不静默选店）：
     *  1) token 给出 mer_id → 它即唯一真源；且必须落在该 uid 的员工绑定集合内，否则 403。
     *     （V6MerchantAuthMiddleware 已把 eb_merchant_admin.mer_id 与 token.mer_id 比对过一次，
     *       这里再按 eb_meishida_merchant_staff 校一次，防「admin 行有、员工绑定无」的历史脏数据越权写。）
     *  2) token 未给出 mer_id（上下文缺失）：
     *     - 该 uid 只有 1 家店 → 用这一家（与旧行为等价，不放大权限）；
     *     - 该 uid 绑定多家店 → 400 MERCHANT_AMBIGUOUS（要求前端指定店铺，绝不按 uid 猜）。
     *  3) 都定不下来 → 403 MISSING_MERCHANT_IDENTITY。
     */
    private function assertWriteScope(array $ctx, int $merId, int $uid): int
    {
        if ($merId > 0) {
            if ($uid > 0 && empty($ctx['staff'])) {
                throw new V6WriteException(403, 'MERCHANT_SCOPE_DENIED', '当前账号不属于该店铺，请重新登录后再试', [
                    'missing' => 'mer.scope',
                ]);
            }
            return $merId;
        }
        if ($uid <= 0) {
            throw new V6WriteException(403, 'MISSING_MERCHANT_IDENTITY', '品牌身份上下文缺失，请重新登录后再试', [
                'missing' => 'mer_id',
            ]);
        }
        $mers = Db::name('meishida_merchant_staff')->where('uid', $uid)->where('is_del', 0)->column('mer_id');
        $mers = array_values(array_unique(array_map('intval', (array)$mers)));
        if (count($mers) > 1) {
            throw new V6WriteException(400, 'MERCHANT_AMBIGUOUS',
                '当前账号绑定多家店铺，请在品牌端选择店铺后重试', ['mer_ids' => $mers]);
        }
        if (count($mers) === 1) return (int)$mers[0];
        throw new V6WriteException(403, 'MISSING_MERCHANT_IDENTITY', '当前账号未绑定任何店铺，无法发布商品', [
            'missing' => 'mer_id',
        ]);
    }

    private function saveTypeOf(array $payload): string
    {
        $t = strtolower(trim((string)($payload['save_type'] ?? 'draft')));
        return $t === 'submit' ? 'submit' : 'draft';
    }

    /**
     * 2026-12-23 取消多档位价：识别旧客户端仍在提交的档位参数，供响应回 filter_ignored（忽略且不报错）。
     * @return array<int,array{field:string,count:int,reason:string}>
     */
    private function ignoredTierFields(array $payload): array
    {
        $out = [];
        foreach (['tiers', 'tier_prices'] as $key) {
            if (!array_key_exists($key, $payload)) continue;
            $rows = is_array($payload[$key]) ? $payload[$key] : [];
            if (!$rows) continue;
            $out[] = ['field' => $key, 'count' => count($rows), 'reason' => '已取消多档位价，商品按各规格售价成交'];
        }
        return $out;
    }

    /** @return array<int,array> */
    private function listOf($v): array
    {
        if (is_array($v)) return array_values($v);
        $s = trim((string)$v);
        if ($s === '') return [];
        if ($s[0] === '[' || $s[0] === '{') {
            $d = json_decode($s, true);
            if (is_array($d)) return array_values($d);
        }
        return array_values(array_filter(array_map('trim', explode(',', $s)), static fn($x) => $x !== ''));
    }

    private function numOrNull($v): ?float
    {
        if ($v === null || $v === '') return null;
        return is_numeric($v) ? round((float)$v, 2) : null;
    }

    private function intOrNull($v): ?int
    {
        if ($v === null || $v === '') return null;
        return is_numeric($v) ? (int)$v : null;
    }

    /**
     * 待审区里的新配送方式（int[]，升序）；没有待审或待审不含配送方式 → []。
     * 只读展示用（详情页「待审：同城配送」），不参与写入判断。
     */
    private static function pendingDeliveryWays(int $productId): array
    {
        $pending = ProductMaterialPendingService::load($productId);
        if (!array_key_exists('delivery_way', $pending)) {
            return [];
        }
        $out = [];
        foreach (explode(',', (string)$pending['delivery_way']) as $v) {
            $n = (int)trim($v);
            if (in_array($n, [1, 2, 3], true) && !in_array($n, $out, true)) $out[] = $n;
        }
        sort($out);
        return $out;
    }

    /**
     * 配送方式归一（全站唯一真源，2026-12-20 配送方式 1+2+3）：
     *   · 接受 [1,2,3] / "1,2,3" / ['自提','同城'] / [{value:1}] / "同城配送"；
     *   · 输出按 1,2,3 升序的逗号串（与 eb_store_product.delivery_way varchar(100) 同格式）；
     *   · **严格**：出现无法识别的值 → 400（旧实现静默丢弃非法值 → 商户以为改成功了，其实没改）；
     *   · 未提交（null / 空串 / 空数组 / 全空元素）→ 返回 ''，由调用方决定「保留原值」还是「取商户类型默认值」。
     *
     * 被 V6MerchantProductWriteService（/m6/api/product/save 资料变更通道）复用，禁止各自再写一套。
     *
     * @param mixed $raw
     * @return string '' = 未提交；否则形如 '1,3'
     * @throws V6WriteException 400 PARAM_INVALID（非法值）
     */
    public static function normalizeDeliveryWay($raw): string
    {
        if ($raw === null) {
            return '';
        }
        $map = ['自提' => 1, '到店自提' => 1, '快递' => 2, '同城' => 3, '同城配送' => 3, '自配送' => 3, '商家配送' => 3];
        if (is_array($raw)) {
            $list = $raw;
        } else {
            $s = trim((string)$raw);
            $list = ($s === '') ? [] : (strpos($s, ',') !== false ? explode(',', $s) : [$s]);
        }
        $out = [];
        foreach ($list as $one) {
            if (is_array($one)) $one = $one['value'] ?? $one['code'] ?? '';
            $s = trim((string)$one);
            if ($s === '') continue;
            if (isset($map[$s])) {
                $out[] = $map[$s];
            } elseif (is_numeric($s) && in_array((int)$s, [1, 2, 3], true)) {
                $out[] = (int)$s;
            } else {
                throw new V6WriteException(
                    400,
                    'PARAM_INVALID',
                    '配送方式只能是 到店自提(1) / 快递(2) / 同城配送(3)，不接受「' . $s . '」',
                    ['field' => 'delivery_ways']
                );
            }
        }
        $out = array_values(array_unique($out));
        if (!$out) {
            return '';
        }
        // 2026-12-27：先只支持同城配送（到店自提 / 快递下架隐藏）；旧客户端传 1/2 也统一落为 3
        return '3';
    }

    /** 由错误文案猜字段（用于 400 data.field，仅辅助，不改变 fail-closed 语义） */
    private function guessField(string $msg): string
    {
        $map = [
            '商品名称' => 'store_name', '平台分类' => 'cate_id', '分类' => 'cate_id', '主图' => 'image',
            '售价' => 'price', '库存' => 'stock', '成本' => 'cost', '档位' => 'tiers', '规格' => 'skus',
            '合规' => 'compliance', '净含量' => 'net_content', '保质期' => 'shelf_life', '产地' => 'origin',
            '生产商' => 'producer', '许可证' => 'license_no', '执行标准' => 'exec_standard', '贮存' => 'storage',
            '单位' => 'unit_name',
        ];
        foreach ($map as $kw => $field) {
            if (mb_strpos($msg, $kw) !== false) return $field;
        }
        return 'body';
    }
}
