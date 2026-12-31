<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家商品管理（C1/D-421）
// | 鉴权：小程序 uid -> eb_meishida_merchant_staff（写操作要求 role=1）
// | 保存：复用 CRMEB ProductRepository::checkParams/create/edit（多规格 attr/attrValue）
// | 旁路：eb_product_tier_price（每 SKU 最多 3 档、单档折扣≤15%）
// |       eb_meishida_product_ext（冻品 7 字段）
// | D-458：商品详情多行文本 -> 段落 HTML（转义，入 eb_store_product_content）
// | P0-20261212：发布=publish 由「免审直上架」改为「提交审核」，审核台通过后才上架；
// |             编辑已审核商品的内容自动转复审（价格/库存等交易字段免审）；存量已上架商品不回退
// | P1-20261212：接住商品分类 v3 编码 cate_code 落 eb_store_product.cate_code（生产无 l1/l2 列）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\store\product\ProductRepository;
use app\common\repositories\store\product\SpuRepository;
use app\common\service\meishida\SpuSyncService;
use app\common\repositories\system\merchant\MerchantRepository;
use app\common\services\meishida\ProductAuditOperatorService;
use app\common\services\meishida\ProductPublishGuardService;
use app\common\services\meishida\SkuNameService;
use app\common\services\meishida\SkuUnitService;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class MerchantProductRepository
{
    const STAFF_TABLE = 'meishida_merchant_staff';
    const EXT_TABLE = 'meishida_product_ext';
    const TIER_TABLE = 'product_tier_price';
    /** 旧四类客户类型：仅用于兼容旧客户端提交的 tier_prices（迁移时以 restaurant 为基线） */
    const CUSTOMER_TYPES = ['wholesale', 'chain', 'restaurant', 'canteen'];
    /** 2026-12-16 按件数档位价：内部沿用 restaurant 作为通用档存储键，界面不再出现客户类型 */
    const TIER_UNIVERSAL_TYPE = 'restaurant';
    /**
     * 2026-12-22 B1：saveTiers 跳过空价/0 价档位行时记下的说明（哪几档没落库）。
     * 调用方用 pullTierWarnings() 取走后拼进响应 warnings，商家能看到「这几档被忽略了」。
     * 之所以不是直接抛错：老板点名的 bug 就是「留空第二档 → 整单提交失败 + 已填内容丢失」。
     */
    private array $tierWarnings = [];
    const CONTENT_MAX = 2000;
    const FROZEN_FIELDS = [
        'variety' => 64,
        'brand_name' => 64,
        'standard_no' => 64,
        'shelf_life' => 64,
        'storage_temp' => 64,
        'exec_standard' => 64,
        'glaze_rate' => 32,
        'box_spec' => 64,
    ];
    /**
     * P0-2 预包装合规字段（落 eb_meishida_product_ext；小程序端 compliance 子对象提交）
     * 必填校验见 ProductSchemaService::requiredComplianceFields()（2026-12-23：必填 2 项=保质期/储存温度，其余全部选填（含包装图）/进口条件项）
     * 外部 key：storage（→ ext.storage_temp）、exec_standard、box_spec、shelf_life；其余同名。
     */
    const COMPLIANCE_FIELDS = [
        'net_content' => 64,
        'shelf_life' => 64,
        'origin' => 64,
        'is_import' => 1,
        'import_docs' => 500,
        'producer' => 128,
        'license_no' => 64,
        'exec_standard' => 64,
        'packaging_image' => 500,
        'storage' => 64,
        'box_spec' => 64,
    ];
    /** 外部合规 key → ext 列（storage → storage_temp；其余同名） */
    const COMPLIANCE_COLUMN_MAP = [
        'storage' => 'storage_temp',
        'storage_temp' => 'storage_temp',
    ];
    /** 1.0.273 5+2 新端标记 TTL：180 天（≥90 天，覆盖长草稿；Redis flush 丢失仅退化为旧端口径，不会误拦） */
    const COMPLIANCE_CLIENT_TTL = 15552000;
    const COMPLIANCE_CLIENT_KEY_PREFIX = 'msd_comp52_';
    /**
     * 1.0.274 自定义规格可编辑标记（P2）：
     * - 仅当 1.0.274 小程序在保存 payload 中显式提交 custom_specs（本次会话新增的自定义规格名）时才写入；
     * - 落 eb_meishida_product_ext.custom_specs（JSON 数组，1 列 DDL），详情原样回显；
     * - 旧非标规格（整件/半件/1箱=10包 等）不会被写入 → 继续按旧规格只读兼容，不误判；
     * - 标记仅为元数据：不改 SKU/价格/库存结构，不参与提交校验；列缺失/值非法时静默降级为空（旧行为）。
     */
    const CUSTOM_SPEC_MAX = 20;
    const CUSTOM_SPEC_MIN_LEN = 2;
    const CUSTOM_SPEC_MAX_LEN = 8;
    const CUSTOM_SPEC_PRESETS = ['1件', '1箱', '1组'];
    /** 与小程序自定义规格同口径：中文/字母/数字 + . / - ×（排除空格、<>、HTML、控制字符、emoji） */
    const CUSTOM_SPEC_PATTERN = '/^[\x{4e00}-\x{9fa5}A-Za-z0-9.\/\-×]+$/u';
    /**
     * 商品审核状态（口径真源 backend/backup/d-product-p0.sql：0草稿 1待审 2驳回 3已上架）
     * 与 sp 商品审核台 PortalProductController::list/reviewDecide、生产存量 195 条 audit_status=3 一致。
     */
    const AUDIT_DRAFT = 0;
    const AUDIT_PENDING = 1;
    const AUDIT_REJECTED = 2;
    const AUDIT_APPROVED = 3;

    /**
     * 商家员工解析：不传 mer_id 时取第一条有效绑定
     * $need 支持 true（旧语义=管理员）或权限码：product_write / order_write / crm_write / finance_view
     * V5.1-A（2026-12-17 口径统一）：单一真源 = role。role=1 店主全权；role=2 只读，一律不授予写权限。
     *   权限码入参仅为「调用点自文档 + 兼容既有签名」保留，不再由 group_type 矩阵放开 role=2。
     *   与已上线 V5 小程序客服 can_reply / 员工管理 / 店铺资料认证（严格 role===1）同源，
     *   与 V5.1 小程序发货（canWrite = role===1）同口径。
     */
    public function staff(int $uid, int $merId = 0, $need = false): array
    {
        $query = Db::name(self::STAFF_TABLE)->where('uid', $uid)->where('is_del', 0);
        if ($merId > 0) $query->where('mer_id', $merId);
        $row = $query->order('role asc,id asc')->find();
        if (!$row) throw new ValidateException('您不是该品牌的员工');
        if ($need) {
            if ((int)$row['role'] === 1) return $row; // 管理员全权
            // V5.1 P0（2026-12-18 商户员工权限）：签名不变，$need 支持三类取值：
            //   ① true                → 仅管理员（店主）
            //   ② 旧能力码             → 映射为新权限码后判权（product_write→product.edit、order_write→order.ship…）
            //   ③ 新权限码（含 .）      → 直接判权
            // 判权走 MerchantPermService（fail-closed）；perms_json 为空时回落旧只读语义（部署顺序无关）。
            // 文案刻意保留「仅商家管理员 / 员工分组 / 无此权限」关键词：小程序 isNoPermMsg 靠它做只读降级，而非报错死循环。
            $svc = app()->make(\app\common\services\meishida\MerchantPermService::class);
            if (is_string($need) && $need !== '') {
                $code = \app\common\services\meishida\MerchantPermService::normalizeCode($need);
                if ($code !== '' && $svc->canWithRow($row, $code)) return $row;
                if ($code !== '') throw new ValidateException($svc->denyMessage($code));
                // 未知 cap：沿用旧约定 *_view 放行、其余拒绝（fail-closed）
                if (substr($need, -5) === '_view') return $row;
                throw new ValidateException('当前员工分组无此权限（只读）：只读员工不能执行该操作，请主账号处理');
            }
            throw new ValidateException('仅品牌管理员可操作商品');
        }
        return $row;
    }

    /**
     * D-778 员工分组与权限矩阵
     * V5.1-A 起降级为「role=1 内部细分预留」：对 role=2 一律不生效（见 staff()）。
     * 保留常量与 groupName() 的用途：① 小程序 /api/meishida/merchant/staff/groups 定义文案不变；
     * ② 已落库的 group_type 仍能正确显示中文名；③ 未来若确需「能打单不能改价」的中间态，
     *    按新 cap 重新设计与评审，不复用本矩阵擅自放开 role=2。
     */
    const GROUP_PERMS = [
        'operation' => ['product_write', 'order_write', 'dashboard_view'],
        'sales'     => ['crm_write', 'invite_write', 'order_view'],
        'service'   => ['aftersale_write', 'order_view', 'crm_view'],
        'finance'   => ['finance_view', 'order_view', 'dashboard_view'],
        'general'   => [],
    ];

    public static function groupName(string $group): string
    {
        $map = ['operation' => '运营', 'sales' => '销售', 'service' => '客服', 'finance' => '财务', 'general' => '只读'];
        return $map[$group] ?? '只读';
    }

    /**
     * 回归遗留 P1-2：商户被平台停用（status=0）/删除（is_del=1）/未过审（mer_state!=1）后，
     * 商户端写入口（新建/编辑/发布）一律拒绝，与 C 端商品详情（StoreProduct::assertMerchantOpen）
     * 及下单链（StoreOrderCreateRepository::assertMerchantOpen）同口径。
     * 下架（offline）不拦：停用期间仍需允许商户/平台把商品止损下架。
     */
    private function assertMerchantOpen(int $merId): void
    {
        $merchant = $merId > 0 ? app()->make(MerchantRepository::class)->get($merId) : null;
        if (!$merchant
            || (int)($merchant['is_del'] ?? 1) === 1
            || (int)($merchant['status'] ?? 0) !== 1
            || (int)($merchant['mer_state'] ?? 0) !== 1) {
            throw new ValidateException('店铺已停用，不能发布/编辑商品');
        }
    }

    public function createProduct(int $uid, array $payload): array
    {
        // F-1（2026-12-20）：写路径不再「按 uid 猜店」。
        //  payload 带 mer_id（M6 = token 上下文，小程序 = 前端选中的店铺）→ 只在该店校验绑定；
        //  payload 不带 mer_id 且该 uid 绑定多家 → 400 明确歧义，绝不静默选一家（原 staff($uid,0) 会按 role/id 取第一条）。
        $merId = $this->resolveWriteMerId($uid, (int)($payload['mer_id'] ?? 0), 'product_write');
        $this->assertMerchantOpen($merId);
        $this->assertSubmittedSkuRequired($payload);
        $productRepo = app()->make(ProductRepository::class);
        $params = $this->normalizeProductParams($payload, $merId);
        $data = $productRepo->checkParams($params, $merId);
        $productId = (int)$productRepo->create($data, 0);
        if ($productId <= 0) throw new ValidateException('商品创建失败');
        // 2026-12-20 补丁（spu-newpath-fix）：新建后按主表回刷一次 SPU。create() 本身已写 SPU（含 ot_price），
        // 这里兜底「补建缺失行 / 纠正历史零值」，幂等（safeSync 内部 catch，失败只记日志、不影响创建结果）。
        app()->make(SpuSyncService::class)->safeSync($productId, $merId);
        Cache::delete('_get_content' . $productId);
        if (array_key_exists('tier_prices', $payload)) $this->saveTiers($productId, (array)$payload['tier_prices']);
          $this->syncTier1($productId);
        if (array_key_exists('frozen_attrs', $payload)) $this->saveFrozen($productId, (array)$payload['frozen_attrs']);
        $compIn = $this->normalizeCompliancePayload($payload);
        if ($compIn) $this->saveCompliance($productId, $compIn);
        // 1.0.273 5+2：记录本次保存端类型（新端=payload 带 storage/exec_standard/box_spec 键；旧端=frozen_attrs legacy）
        $this->markComplianceClient($productId, $this->isNewCompliancePayload($payload));
        if (array_key_exists('video_cover', $payload)) $this->saveVideoCover($productId, (string)$payload['video_cover']);
        if (array_key_exists('product_params', $payload)) $this->saveProductParams($productId, (array)$payload['product_params']);
        // P0：新建商品固定为「草稿」，必须走 publish 提交审核，ext 行由本方法保证存在
        $this->saveAuditStatus($productId, self::AUDIT_DRAFT);
        // P0-3：保存即自动算质量分（不再等运营手动「重算」）
        $this->recalcQuality($productId);
        // 1.0.274 P2：自定义规格可编辑标记（仅新端显式提交 custom_specs 时写入；旧非标不标记）
        $this->saveCustomSpecsForProduct($productId, $payload, true);
        return ['product_id' => $productId, 'mer_id' => $merId, 'is_show' => 0, 'audit_status' => self::AUDIT_DRAFT];
    }

    public function updateProduct(int $uid, int $id, array $payload): array
    {
        // F-1（2026-12-20）：同 createProduct —— 有 mer_id 只认它，无 mer_id 且多店绑定 → 400 歧义（不猜）。
        $merId = $this->resolveWriteMerId($uid, (int)($payload['mer_id'] ?? 0), 'product_write');
        $this->assertMerchantOpen($merId);
        $this->assertSubmittedSkuRequired($payload);
        $product = $this->owned($merId, $id);
        // 复审判定所需的前后快照：ext 审核状态 + 规格结构（在 edit 重写 SKU 前取）
        $extBefore = Db::name(self::EXT_TABLE)->where('product_id', $id)->find() ?: [];
        $attrBefore = Db::name('store_product_attr')->where('product_id', $id)
            ->field('attr_name,attr_values')->select()->toArray();
        $contentBefore = $this->contentToText((string)$this->existingContent($id));
        // ---- M1 双轨（2026-12-19）：在售商品「资料变更」→ 新值进 ext.pending_payload 待审区，
        // 主表/内容表/SPU 一律保持旧值、商品不下架；审核通过 apply、驳回 discard（仍售）。
        // 复审判定所需的快照全部在 edit() 之前取好，因此这里可以先判后写（避免"先写新值再回滚"）。
        // 判定逻辑整段收在 auditDecision()（纯函数、不碰 DB），改口径只改那一处，断言脚本也直接复跑它。
        $auditRequired = \app\common\services\meishida\ProductAuditConfig::required();
        $pendingSupported = \app\common\services\meishida\ProductMaterialPendingService::supported();
        $decision = $this->auditDecision(
            $payload, $product, $extBefore, $attrBefore, $contentBefore, $auditRequired, $pendingSupported
        );
        $wasLive = $decision['live'];
        $reaudit = $decision['reaudit'];
        $usePending = $decision['use_pending'];
        // 2026-12-31 老板拍板「小程序改供货价也走待审」：只要有「对外生效版本」（在售 / 审核已通过 /
        // 已有供货价待审），小程序链改供货价的新值写进 ext.pending_payload（cost / sku_cost），
        // 主表与 SKU 保持旧值、ext.audit_status 转待审 —— 与电脑端同一条平台审核队列（审核台展示旧→新，
        // 通过后由 ProductMaterialPendingService::apply() 落新值；审核期间分润仍按旧供货价结算）。
        // 售价/库存照常即时生效；增删规格无法逐行对齐，仍在 splitCostForPendingLegacy() 里 fail-closed 拦下。
        $pendingNow = \app\common\services\meishida\ProductMaterialPendingService::load($id);
        $pendingOnlyCost = !empty($pendingNow)
            && !array_diff(array_keys($pendingNow), [
                \app\common\services\meishida\ProductMaterialPendingService::COST_KEY,
                \app\common\services\meishida\ProductMaterialPendingService::SKU_COST_KEY,
            ]);
        $costReviewRequired = $auditRequired && $pendingSupported && (
            \app\common\services\meishida\ProductMaterialPendingService::costReviewRequired(
                (int)($extBefore['audit_status'] ?? -1),
                (int)($product['is_show'] ?? 0)
            ) || $pendingOnlyCost
        );
        $pendingMaterial = [];
        $costPending = [];
        $costCancelKeys = [];
        $costDropProduct = false;
        $costCancelStale = false;
        $costReverted = 0;
        // 2026-12-31：新端（小程序编辑页回显「待审新价」）带 cost_pending_aware=1 + cost_pending_ack（加载时的待审基线摘要）——
        // 把某规格供货价改回「当前生效价」保存 = 撤销该规格的待审供货价；
        // 旧端/电脑端输入框只看得到生效价，回传同值只表示「没改供货价」→ 不动待审区；
        // 基线不一致（他人已更新/清空待审）→ 不撤销，回执 cost_cancel_stale=1 让编辑页刷新。
        $costPendingAware = !empty($payload['cost_pending_aware']);
        $costPendingAck = is_scalar($payload['cost_pending_ack'] ?? null) ? trim((string)$payload['cost_pending_ack']) : '';
        $writePayload = $payload;
        $productRepo = app()->make(ProductRepository::class);
        if ($costReviewRequired) {
            [$writePayload, $costPending, $costCancelKeys, $costDropProduct, $costCancelStale, $costReverted] =
                $this->splitCostForPendingLegacy($writePayload, $product, (int)$id, $pendingNow, $costPendingAware, $costPendingAck);
            if ($costPending || $costCancelKeys || $costDropProduct) {
                // G5 同权（2026-12-20 定稿）：改/撤供货价 = 改价权限 product.price.edit（电脑端同一操作强制此码，小程序旧链补齐）
                $this->staff($uid, $merId, 'product.price.edit');
            }
        } elseif ($this->payloadChangesCost($writePayload, $product, (int)$id)) {
            // 草稿/驳回且未上架（改供货价直接写库，不生成待审）：同样必须 product.price.edit（与电脑端 G5 同权，fail-closed）
            $this->staff($uid, $merId, 'product.price.edit');
        }
        if ($usePending) {
            // 先按「新值」跑一遍归一+校验（不写库），把规范后的新值与待审区字段摘出来；
            // 再用「旧值」覆盖写库 payload —— 主表/SPU 因此一个字节都不会被新值碰到。
            $paramsNew = $this->normalizeProductParams($payload, $merId, (int)$id);
            $productRepo->checkParams($paramsNew, $merId, (int)$id);
            [$pendingMaterial, $writePayload] = $this->m1SplitPendingMaterial($payload, $paramsNew, $product, $id);
        }
        $params = $this->normalizeProductParams($writePayload, $merId, (int)$id);
        $data = $productRepo->checkParams($params, $merId, $id);
        // 2026-12-20 13:35 免审口径：主图 / 图集即时生效 —— 这里算出「本次真正变了的图片字段」，
        // 主表由 edit() 直接写新值、SPU 由下方 safeSync 回刷；不进待审区、不触发复审。
        $instantFields = [];
        if (array_key_exists('image', $payload)) {
            $newImage = (string)($params['image'] ?? '');
            if (trim($newImage) !== trim((string)($product['image'] ?? ''))) {
                $instantFields[] = 'image';
            }
        }
        if (array_key_exists('slider_image', $payload)) {
            // 2026-12-20 P0 修复：normalizeProductParams() 已把 slider_image 归一成 string[]（parseImageList），
            // 这里再 (string) 强转数组 → PHP「Array to string conversion」→ ThinkPHP 转 ErrorException → 小程序
            // 「提交审核/保存」恒 500「系统错误」（2026-12-20 16:13 起）。必须按主表存储口径转逗号串。
            $newSlider = ProductPublishGuardService::normalizeImageCsv($params['slider_image'] ?? '');
            if (trim($newSlider) !== trim((string)($product['slider_image'] ?? ''))) {
                $instantFields[] = 'slider_image';
            }
        }
        if ($usePending) {
            // 详情富文本按旧 HTML 原样写回（双轨期间内容表也是旧值）
            $oldHtml = $this->existingContent($id);
            $data['content'] = $oldHtml === null ? '' : $oldHtml;
        }
        $productRepo->edit($id, $data, $merId, 0);
        // 2026-12-20 13:35：主图/图集即时生效 → 摘掉历史 pending 里残留的同名键，
        // 否则该商品将来复盘审核通过时，apply() 会用待审区里的旧图覆盖掉这次刚改的新图。
        if ($instantFields) {
            \app\common\services\meishida\ProductMaterialPendingService::dropFields($id, $instantFields);
        }
        // 2026-12-20 补丁（spu-newpath-fix）：「先建后改价/改划线价/改库存/改名称」的缺口都在这里。
        // 小程序 POST /api/meishida/merchant/product/update/:id 直落主表后不回刷 SPU，
        // 且 edit() 历史上会把 spu.ot_price 写成 0（本次已在 ProductRepository::edit 修根）。
        // 这里按主表当前值整行回刷，作为交易字段（价格/划线价/库存/名称）写入后的最终一致性保证。
        app()->make(SpuSyncService::class)->safeSync($id, $merId);
        // 1.0.273：1.0.273 小程序已删「最低销售价/第二档加价」且不再写旧 min_price；未显式传 min_price 时
        // 把主表/SKU 旧值清零，避免历史隐藏值继续影响 P1b/后台兼容字段或风险提示（显式传入时保持旧行为）。
        if (!array_key_exists('min_price', $payload)) {
            Db::name('store_product')->where('product_id', $id)->where('min_price', '<>', 0)->update(['min_price' => 0]);
            Db::name('store_product_attr_value')->where('product_id', $id)->where('min_price', '<>', 0)->update(['min_price' => 0]);
        }
        Cache::delete('_get_content' . $id);
        Cache::tag('get_product')->clear();
        if (array_key_exists('tier_prices', $payload)) $this->saveTiers($id, (array)$payload['tier_prices']);
          $this->syncTier1($id);
        if (array_key_exists('frozen_attrs', $writePayload)) $this->saveFrozen($id, (array)$writePayload['frozen_attrs']);
        $compIn = $this->normalizeCompliancePayload($writePayload);
        if ($compIn) $this->saveCompliance($id, $compIn);
        // 1.0.273 5+2：新端保存写入/续期标记（TTL 180 天）；旧端保存清除标记（publish 回退旧 4 项兼容）
        $this->markComplianceClient($id, $this->isNewCompliancePayload($payload));
        if (array_key_exists('video_cover', $writePayload)) $this->saveVideoCover($id, (string)$writePayload['video_cover']);
        if (array_key_exists('product_params', $writePayload)) $this->saveProductParams($id, (array)$writePayload['product_params']);
        // 1.0.274 P2：自定义规格可编辑标记（显式提交→按当前规格值过滤；未提交→保留旧标记∩当前规格值，旧非标不误判）
        $this->saveCustomSpecsForProduct($id, $writePayload, false);

        // P0-3 编辑复审（默认规则）：价格/库存/档位价/配送/限购等交易字段免审，
        // 名称/图片/类目/详情/规格/合规参数等「内容」变更需重新审核。
        // 已在售（含存量无 ext 行/历史 audit_time 为空的老商品）一律视为「已审核基线」，
        // 内容变更即转复审；这样存量 195 条在售商品不会因缺少审核行而绕过复审。
        // 说明：$reaudit / $wasLive / $wasApproved / $auditRequired / $usePending 都在 edit() 之前
        // 由 auditDecision() 算好（双轨判定需要）；这里只按判定结果落库。
        $autoKeptOnline = $decision['keep_approved'];
        if ($autoKeptOnline) {
            // 1.0.271 免审核开关：内容变更不触发复审、不下架；保持已通过状态（补 audit_time 以便后续 approvedAudit 判定）
            $keepTime = (string)($extBefore['audit_time'] ?? '');
            $this->saveAuditStatus($id, self::AUDIT_APPROVED, [
                'audit_time' => $keepTime !== '' ? $keepTime : date('Y-m-d H:i:s'),
                'reject_reason' => '',
            ]);
        }
        $pendingAuditAfter = null;
        if ($usePending || $costPending || $costCancelKeys || $costDropProduct) {
            // 在售 + 需审核：不下架、不切 SPU，只把新值落待审区（主表/SKU 已是旧值）；
            // 仅撤销（改回生效价）且待审区清空时，审核态复位「已通过」，商品上下架不动
            $pendingAuditAfter = Db::transaction(function () use ($id, $pendingMaterial, $costPending, $costCancelKeys, $costDropProduct, $usePending, $product) {
                $svc = \app\common\services\meishida\ProductMaterialPendingService::class;
                $svc::lock($id);
                if ($pendingMaterial) {
                    $svc::merge($id, $pendingMaterial);
                }
                $hasCancel = !empty($costCancelKeys) || $costDropProduct;
                if ($hasCancel) {
                    $svc::dropCostEntries($id, $costCancelKeys, $costDropProduct);
                }
                if ($costPending) {
                    $svc::merge($id, $costPending);
                }
                if ($usePending || $costPending) {
                    $this->saveAuditStatus($id, self::AUDIT_PENDING, [
                        'submit_time' => date('Y-m-d H:i:s'),
                        'reject_reason' => '',
                    ]);
                    return self::AUDIT_PENDING;
                }
                if (!$hasCancel) {
                    return null;
                }
                $remain = $svc::load($id);
                if (!empty($remain)) {
                    // 其余规格/字段仍在待审：保持待审态
                    $this->saveAuditStatus($id, self::AUDIT_PENDING, ['reject_reason' => '']);
                    return self::AUDIT_PENDING;
                }
                // 待审区已空：只有「本来就有已通过基线（有审核时间快照 / 已通过 / 在售）」的商品才复位「已通过」；
                // 加锁后重读 ext 行（不用事务外旧快照），无基线的（如首次待审的草稿）保持原状态，不能借撤销把商品标成已通过
                $extNow = Db::name(self::EXT_TABLE)->where('product_id', $id)->find() ?: [];
                $nowStatus = isset($extNow['audit_status']) ? (int)$extNow['audit_status'] : null;
                $keepTime = trim((string)($extNow['audit_time'] ?? ''));
                $hasApprovedBaseline = $keepTime !== '' || $nowStatus === self::AUDIT_APPROVED || (int)($product['is_show'] ?? 0) === 1;
                if (!$hasApprovedBaseline) {
                    // 原本就没有已通过版本（草稿/未上架且无审核时间快照）：不能留着 1（待审区空却卡在「审核中」→ publish 恒返回审核中），回草稿
                    $this->saveAuditStatus($id, self::AUDIT_DRAFT, ['reject_reason' => '']);
                    return self::AUDIT_DRAFT;
                }
                $extra = [
                    'audit_time' => $keepTime !== '' ? $keepTime : date('Y-m-d H:i:s'),
                    'reject_reason' => '',
                ];
                if (isset($extNow['audit_admin_name']) && (string)$extNow['audit_admin_name'] !== '') {
                    $extra['audit_admin_id'] = (int)($extNow['audit_admin_id'] ?? 0);
                    $extra['audit_admin_name'] = (string)$extNow['audit_admin_name'];
                }
                $this->saveAuditStatus($id, self::AUDIT_APPROVED, $extra);
                return self::AUDIT_APPROVED;
            });
        } elseif ($reaudit) {
            if ($wasLive) {
                // 在售商品内容变更：先下架转待审，审核通过后由审核台自动重新上架
                Db::name('store_product')->where('product_id', $id)->update(['is_show' => 0]);
                $this->saveAuditStatus($id, self::AUDIT_PENDING, [
                    'submit_time' => date('Y-m-d H:i:s'),
                    'reject_reason' => '',
                ]);
                app()->make(SpuRepository::class)->changeStatus($id, 0);
            } else {
                // 已审核通过但当前下架：内容变更后原审核失效，回到草稿，需商户重新提交审核
                $this->saveAuditStatus($id, self::AUDIT_DRAFT, ['reject_reason' => '']);
            }
        }
        // 落库后的审核状态与上下架一律取 auditDecision() 的预判，不在这里二次判断（避免两套口径）；
        // 例外：供货价进待审区 / 改回生效价撤销待审 → 以待审区事务的结论为准（审核队列只查 audit_status=1）
        $auditAfter = $pendingAuditAfter !== null ? $pendingAuditAfter : $decision['audit_after'];
        $hasCostCancel = !empty($costCancelKeys) || $costDropProduct;
        if ($costPending) {
            $message = ($costReverted > 0 ? '已撤销 ' . $costReverted . ' 项待审供货价；' : '')
                . '售价/库存已生效；供货价已提交平台审核，审核期间仍按原供货价结算';
            if ($usePending) {
                $message = '已保存并提交资料变更审核；' . $message;
            }
        } elseif ($hasCostCancel) {
            $message = $auditAfter === self::AUDIT_APPROVED
                ? '已保存；待审供货价已撤销，按当前生效供货价结算'
                : '已保存；已撤销该规格的待审供货价，其余变更仍待平台审核';
        } elseif ($usePending) {
            $message = '已保存并提交资料变更审核；审核期间买家继续看到当前信息，商品不会下架';
        } elseif ($reaudit) {
            $message = $wasLive
                ? '已保存，商品内容变更需重新审核，审核通过后自动重新上架'
                : '已保存，商品内容变更需重新提交审核';
        } elseif ($autoKeptOnline) {
            $message = '保存成功（当前免审核，内容变更无需复审）';
        } elseif (!empty($decision['content_changed'])) {
            $message = '保存成功，资料修改已生效';
        } else {
            $message = '保存成功';
        }
        // 2026-12-20 13:35：主图/图集免审即时生效，回执里把「已更新」说清楚（不要让商户以为要等审核）
        $instantLabels = array_map(
            static fn($f) => \app\common\services\meishida\ProductMaterialPendingService::immediateLabel($f),
            $instantFields
        );
        if ($instantLabels) {
            $instantNote = implode('、', $instantLabels) . '已更新（保存即生效，无需审核）';
            $message = ($usePending || $reaudit || $costPending || $hasCostCancel)
                ? $message . '；' . $instantNote
                : $instantNote;
        }
        if ($costCancelStale) {
            $message .= '；待审供货价已被其他操作更新，本次未撤销，请返回刷新后重试';
        }
        // P0-3：保存即自动算质量分（不再等运营手动「重算」）
        $this->recalcQuality($id);
        // 2026-12-31：回执里的待审供货价 / 剩余待审字段以落库后的待审区为准（部分撤销、只改售价库存时也如实反映）
        $pendingCostAfter = null;
        $pendingRemaining = [];
        if ($costReviewRequired || $costPending || $hasCostCancel) {
            $pendingCostAfter = \app\common\services\meishida\ProductMaterialPendingService::pendingCostOf($id);
            $pendingRemaining = array_keys(\app\common\services\meishida\ProductMaterialPendingService::load($id));
        }
        return [
            'product_id' => $id, 'mer_id' => $merId, 'reaudit' => $reaudit,
            'is_show' => $decision['is_show_after'],
            'kept_online' => (($usePending || $costPending || $hasCostCancel) && $wasLive) ? 1 : 0,
            'pending_fields' => array_merge(array_keys($pendingMaterial), array_keys($costPending)),
            'pending_remaining' => $pendingRemaining,
            // 2026-12-31：供货价改动已写进待审区（与电脑端同一审核队列）；主表/SKU 仍是旧供货价
            'cost_pending' => $costPending ? 1 : 0,
            // 2026-12-31：编辑页把待审供货价改回当前生效价 → 该规格待审已撤销；只统计用户可见的撤销（改回生效价/撤商品级），
            // 改名换键、摘除冗余商品级 cost 不算撤销
            'cost_cancelled' => $costReverted > 0 ? 1 : 0,
            'cost_cancelled_count' => $costReverted,
            // 编辑页带的待审基线已过期（他人已更新待审）→ 本次没有撤销，前端提示刷新
            'cost_cancel_stale' => $costCancelStale ? 1 : 0,
            'cost_pending_hint' => $costPending ? '供货价修改需平台审核，审核期间按原供货价结算' : '',
            'pending_cost' => $pendingCostAfter,
            // 2026-12-20 13:35 免审口径：主图/图集已即时写主表 + 回刷 SPU
            'instant_fields' => $instantFields,
            'instant_labels' => $instantLabels,
            'instant_applied' => $instantFields ? 1 : 0,
            'audit_status' => $auditAfter, 'message' => $message,
        ];
    }

    /**
     * P0 商品发布 = 提交审核（不再免审直上架）
     * - 待审：ext.audit_status=1 + is_show=0 + SPU 不可见，等 sp 商品审核台 reviewDecide 通过后才 is_show=1
     * - 存量兼容：已上架（is_show=1）商品原样返回、不回退；缺 ext 行的老商品补记「已上架」
     * - 已审核通过但当前仅下架：直接重新上架（内容未变更，不重复审核）
     */
    /**
     * 商户提交审核（小程序 doSave → update/create → publish）。
     * 1.0.273 5+2 旧端兼容（关键）：
     *  - 发布请求 body 为空，无法从 payload 判断端版本；故在 create/update 保存时记录「新端标记」：
     *    payload 带 storage/exec_standard/box_spec 键（1.0.273 新端）→ 写标记（TTL 180 天）；旧端（仅 frozen_attrs legacy）→ 清标记。
     *  - publish 见标记（或显式 compliance_version>=2）→ 严格 3 必填（净含量/保质期/贮存条件；缺贮存条件拦截）；
     *    无标记（旧 1.0.272 客户端 / 缓存丢失降级）→ 旧端 2 必填（净含量/保质期）+ 进口条件放行，旧端不因缺 storage 被打挂。
     *  - 新端 publish 成功时续期标记；Redis flush 丢失标记最多退化为旧口径（宽松），不会误拦旧端。
     * @param int|null $complianceVersion 可选：>=2 强制新口径；null 按保存时新端标记判断（controller 不传即按标记）
     */
    public function publish(int $uid, int $id, ?int $complianceVersion = null): array
    {
        // F-1（2026-12-20）：mer_id 取「商品自身归属店」（商品行是唯一权威租户），再在该店校验员工绑定/权限。
        //  原 staff($uid, 0, ...) 对多店账号会取到另一家店 → owned() 误判「商品不存在或无权操作」→ 提交审核恒失败。
        $merId = $this->productWriteMerId($uid, $id, 'product_write');
        $this->assertMerchantOpen($merId);
        $product = $this->owned($merId, $id);
        $now = date('Y-m-d H:i:s');
        $auditRequired = \app\common\services\meishida\ProductAuditConfig::required();
        $ext = Db::name(self::EXT_TABLE)->where('product_id', $id)->find() ?: [];
        $strictFive = $complianceVersion !== null
            ? ($complianceVersion >= 2)
            : $this->isNewComplianceClient($id);

        // 存量兼容：已经在售的商品不回退（只补记审核行，避免审核台统计漏数）
        if ((int)$product['is_show'] === 1) {
            // 2026-12-20 修复（盲审 bug）：在售商品改资料后 update 已把 audit_status 置 1（待审）并写 pending，
            // 紧接着小程序又调 publish —— 旧逻辑会在这里把审核态**抹回 3（已通过）**，
            // 结果「待审变更」既不在审核队列（队列只查 audit_status=1），也没人能审 → 永远盲审。
            // 现在：只要还有「可审核的待审变更」就保持待审，绝不清状态、绝不动上下架。
            $pendingNow = \app\common\services\meishida\ProductMaterialPendingService::load($id);
            if (!empty($pendingNow)) {
                $reviewable = \app\common\services\meishida\ProductMaterialPendingService::summaryForReview($id);
                if ((int)($reviewable['has_pending'] ?? 0) === 1) {
                    $this->saveAuditStatus($id, self::AUDIT_PENDING, ['reject_reason' => '']);
                    $pendingFields = array_column((array)($reviewable['pending_fields'] ?? []), 'field');
                    // diffForReview 会把 sku_cost 展开成 sku_cost.<value_id> 行；只有供货价待审时才说「供货价」
                    $onlyCost = !empty($pendingFields);
                    foreach ($pendingFields as $pf) {
                        $pf = (string)$pf;
                        if ($pf !== 'cost' && $pf !== 'sku_cost' && strpos($pf, 'sku_cost.') !== 0) {
                            $onlyCost = false;
                            break;
                        }
                    }
                    return [
                        'product_id' => $id,
                        'is_show' => 1,
                        'audit_status' => self::AUDIT_PENDING,
                        'kept_online' => 1,
                        'pending_fields' => $pendingFields,
                        'message' => $onlyCost
                            ? '供货价已提交平台审核；审核期间商品照常在售，通过后自动更新'
                            : '资料变更已提交平台审核；审核期间商品照常在售，通过后自动更新',
                    ];
                }
                // pending 里只剩主图/图集等即时生效字段（历史遗留）→ 就地落地并清掉，再按在售处理
                try {
                    \app\common\services\meishida\ProductMaterialPendingService::flushImmediate($id);
                } catch (\Throwable $e) {
                }
            }
            if (!$this->approvedAudit($ext)) {
                $this->saveAuditStatus($id, self::AUDIT_APPROVED, ['audit_time' => $now, 'reject_reason' => '']);
            }
            return ['product_id' => $id, 'is_show' => 1, 'audit_status' => self::AUDIT_APPROVED, 'message' => '商品已在售'];
        }
        // 待审商品重复提交：幂等返回，避免刷 submit_time（免审核开关关闭时不再拦，走下方自动通过）
        if ((int)($ext['audit_status'] ?? self::AUDIT_DRAFT) === self::AUDIT_PENDING && $auditRequired) {
            return ['product_id' => $id, 'is_show' => 0, 'audit_status' => self::AUDIT_PENDING, 'message' => '商品审核中，请等待平台审核'];
        }
        // 已审核通过、仅当前下架：直接重新上架，不重复审核
        if ($this->approvedAudit($ext)) {
            Db::name('store_product')->where('product_id', $id)->update([
                'is_show' => 1,
                'status' => 1,
                'mer_status' => 1,
                'is_used' => 1,
            ]);
            app()->make(SpuRepository::class)->changeStatus($id, 0);
            return ['product_id' => $id, 'is_show' => 1, 'audit_status' => self::AUDIT_APPROVED, 'message' => '已上架'];
        }

        // 提交审核前的基础校验（原上架校验前移，避免半成品进审核队列）
        if (empty($product['image']) || empty($product['store_name']) || empty($product['cate_id'])) {
            throw new ValidateException('商品基础信息不完整');
        }
        $uniques = Db::name('store_product_attr_value')
            ->where('product_id', $id)
            ->where('is_show', 1)
            ->column('unique');
        if (!$uniques) throw new ValidateException('请先添加可售规格');
        // 2026-12-23 取消多档位价：不再校验「每个规格需配置档位价」（一个规格一个价，售价即成交价）
        // 成本价（供货价/最低成本价）必填：每 SKU >0 且 <= 售价（分润/毛利基数；避免 0 成本过审）
        \app\common\services\meishida\ProductPublishGuardService::assertCosts($id, $product, 'merchant');

        // P0-2 预包装合规闸门（2026-12-20 老板拍板口径 3+）：净含量/保质期/贮存条件必填；进口（is_import=1）必须填单证；
        // 产地/生产商/生产许可证号（SC）/执行标准/包装图为选填（产地/生产商/包装图建议填写，缺失不拦提交，审核可要求补图）。
        // 缺失不拦「存草稿」，只拦「提交审核」，提示具体缺项便于商户补齐后重提。
        // B 方案（2026-12-13）：存量商品复审合规临时白名单命中时放行（仅豁免合规必填组，其余校验照旧）
        // 旧 1.0.272 端兼容：无新端标记 → 按旧端 2 必填（净含量/保质期）+ 进口条件（旧端不因缺 storage 被拦）；新端标记 → 严格 3 必填。
        $missingCompliance = $this->missingCompliance($ext, !$strictFive);
        if ($missingCompliance) {
            $whitelist = app()->make(\app\common\services\meishida\ProductComplianceWhitelistService::class);
            if ($whitelist->isWhitelisted($id)) {
                $whitelist->hit($id, 'merchant_publish', $missingCompliance, ['uid' => $uid, 'role' => 'merchant']);
            } else {
                throw new ValidateException('预包装合规信息未填完整，暂不能提交审核（可先存草稿）：'
                    . implode('、', $missingCompliance));
            }
        }
        // 新端发布成功校验：续期标记（TTL 180 天；旧端路径不写标记）
        if ($strictFive) {
            $this->markComplianceClient($id, true);
        }

          // 1.0.271 免审核开关：关闭时提交即自动通过并上架；但负毛利商品必须进平台人工审核
          $negPublish = \app\common\services\meishida\ProductPublishGuardService::negativeProfitIssues($id, $product);
          if (!$auditRequired && empty($negPublish['negative'])) {
              return $this->autoApprove($id, $merId, (string)($product['store_name'] ?? ''), $uid, $now);
          }
        Db::name('store_product')->where('product_id', $id)->update([
            'is_show' => 0,
            'status' => 1,
            'mer_status' => 1,
            'is_used' => 1,
        ]);
        $this->saveAuditStatus($id, self::AUDIT_PENDING, [
            'submit_time' => $now,
            'reject_reason' => '',
        ]);
        // 同步 store_spu.status=0：小程序列表/搜索只认 SPU，待审商品对外不可见
        app()->make(SpuRepository::class)->changeStatus($id, 0);
        // P0 通知 1.0.267：商家端「发布商品」= 提交审核 → product.submitted（文案只写已提交审核）
        try {
            \app\common\services\meishida\NoticeDispatchService::fire('product.submitted', [
                'product_id' => $id,
                'mer_id' => $merId,
                'mer_name' => (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name'),
                'product_name' => (string)($product['store_name'] ?? ''),
                'submit_time' => $now,
                'actor_uid' => $uid,
                'allow_self' => true,
            ]);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('notify v2 product publish fail pid=' . $id . ': ' . $e->getMessage());
        }
          return [
              'product_id' => $id, 'is_show' => 0, 'audit_status' => self::AUDIT_PENDING,
              'message' => !empty($negPublish['negative'])
                  ? '已提交审核（负毛利，需平台人工审核确认），通过后自动上架'
                  : '已提交审核，平台审核通过后自动上架',
          ];
    }

    /** 1.0.271 免审核开关：发布即自动通过并上架（与 SP 审核台通过同口径：is_show=1/status=1 + SPU 同步 + 审核通过通知） */
    private function autoApprove(int $id, int $merId, string $storeName, int $actorUid, string $now): array
    {
        Db::name('store_product')->where('product_id', $id)->update([
            'is_show' => 1,
            'status' => 1,
            'mer_status' => 1,
            'is_used' => 1,
        ]);
        $this->saveAuditStatus($id, self::AUDIT_APPROVED, [
            'audit_time' => $now,
            'submit_time' => $now,
            'reject_reason' => '',
        ]);
        app()->make(SpuRepository::class)->changeStatus($id, 0);
        try {
            Cache::tag('get_product')->clear();
            cache('_get_content_' . $id, null);
        } catch (\Throwable $e) {
        }
        $v2Handled = false;
        try {
            $v2Handled = \app\common\services\meishida\NoticeDispatchService::fire('product.approved', [
                'product_id' => $id,
                'mer_id' => $merId,
                'product_name' => $storeName,
                'reason' => '',
                'result' => '已通过并上架（当前免审核）',
                'audit_time' => $now,
                'actor_admin_id' => 0,
            ]);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('notify product approved (audit off) fail pid=' . $id . ': ' . $e->getMessage());
        }
        if (!$v2Handled) {
            try {
                $uids = Db::name('meishida_merchant_staff')
                    ->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)->column('uid');
                if ($uids) {
                    $notice = app()->make(\app\common\repositories\meishida\MerchantNoticeRepository::class);
                    foreach ($uids as $uid) {
                        $notice->push(
                            (int)$uid,
                            $merId,
                            'product',
                            '商品审核通过',
                            '《' . $storeName . '》已通过平台审核并上架，可正常展示与交易。',
                            '/pages/meishida-merchant/merchant-product-edit?id=' . $id
                        );
                    }
                }
            } catch (\Throwable $e) {
                \think\facade\Log::error('audit off notice fail pid=' . $id . ': ' . $e->getMessage());
            }
        }
        return ['product_id' => $id, 'is_show' => 1, 'audit_status' => self::AUDIT_APPROVED, 'message' => '已上架（当前免审核）'];
    }

    public function offline(int $uid, int $id): array
    {
        // F-1（2026-12-20）：同 publish —— mer_id 取商品自身归属店，不在 uid 名下随便挑一家。
        $merId = $this->productWriteMerId($uid, $id, 'product_write');
        $this->owned($merId, $id);
        Db::name('store_product')->where('product_id', $id)->update(['is_show' => 0]);
        app()->make(SpuRepository::class)->changeStatus($id, 0);
        return ['product_id' => $id, 'is_show' => 0];
    }

    public function detail(int $uid, int $id): array
    {
        // F-2（2026-12-20）：详情按「商品自身归属店」判权，不再用 uid 猜店。
        // 原 staff($uid, 0, false) 对多店账号取到别家店 → owned() 误判「商品不存在或无权操作」→ 本店商品 400。
        $staff = $this->productScopedStaff($uid, $id, false);
        $merId = (int)$staff['mer_id'];
        $this->owned($merId, $id);

        $product = Db::name('store_product')->where('product_id', $id)->field(
            'product_id,store_name,store_info,image,slider_image,cate_id,cate_code,unit_name,keyword,spec_type,price,ot_price,stock,video_link,is_show,status,is_price_negotiable,delivery_way,delivery_free,temp_id,type,pay_limit,create_time'
        )->find();
        if (!$product) throw new ValidateException('商品不存在');
        // P0-A 分类 v3 编辑回显：以库中已存 cate_code 为真源（旧 cate_id 仅前端映射兜底）；
        // 同时下发一级编码/名称，前端无需再查映射表即可原样回显。
        $cateCode = trim((string)($product['cate_code'] ?? ''));
        $product['cate_code'] = $cateCode;
        $product['cate_l1_code'] = $cateCode !== '' ? substr($cateCode, 0, 2) : '';
        $product['cate_name'] = '';
        $product['cate_l1_name'] = '';
        if ($cateCode !== '') {
            $cateRow = Db::table('msd_cate_def')->where('code', $cateCode)->field('parent_code,name')->find();
            if ($cateRow) {
                $product['cate_name'] = (string)$cateRow['name'];
                $product['cate_l1_name'] = (string)Db::table('msd_cate_def')->where('code', (string)$cateRow['parent_code'])->value('name');
            }
        }
        $product['slider_image'] = !empty($product['slider_image']) ? explode(',', (string)$product['slider_image']) : [];
        $product['mer_labels'] = [];

        $attrs = Db::name('store_product_attr')->where('product_id', $id)->order('type asc')->select()->toArray();
        $attr = [];
        foreach ($attrs as $row) {
            $detail = [];
            foreach (explode('-!-', (string)$row['attr_values']) as $value) {
                $detail[] = ['value' => $value];
            }
            $attr[] = ['value' => $row['attr_name'], 'detail' => $detail];
        }
        $product['attr'] = $attr;

        $skus = Db::name('store_product_attr_value')->where('product_id', $id)
            ->field('value_id,sku,unique,detail,price,ot_price,cost,stock,image,is_show,is_default_select,weight,volume,bar_code'
                . (SkuUnitService::available() ? ',unit,box_spec' : ''))
            ->order('value_id asc')->select()->toArray();
        $skuByUnique = [];
        $basePrice = [];
        // 2026-12-23 B1：每个规格自己的售卖单位 / 包装规格；SKU 未填则回退商品级
        $unitFallback = (string)($product['unit_name'] ?? '');
        $boxSpecFallback = SkuUnitService::productBoxSpec($id);
        foreach ($skus as &$sku) {
            // 规格名可自由命名后，sku 列不再等于规格值拼串 —— detail（规格值组合）单独取库里的 detail 列，
            // 编辑页回传的 detail 才不会把组合逻辑改掉（改了就是「规格结构变更」→ 下架重审 + unique 漂移）。
            $combo = SkuNameService::comboOfRow($sku);
            $sku['detail'] = $combo === '' ? [] : explode(',', $combo);
            $sku['combo'] = $combo;
            $sku['name'] = (string)$sku['sku'];
            $sku['unit'] = SkuUnitService::unitOf($sku, $unitFallback);
            $sku['box_spec'] = SkuUnitService::boxSpecOf($sku, $boxSpecFallback);
            $skuByUnique[(string)$sku['unique']] = $sku['sku'];
            $basePrice[(string)$sku['unique']] = (float)$sku['price'];
        }
        unset($sku);
        $product['attrValue'] = $skus;

        // 2026-12-31：供货价待审回显 —— 主表/SKU 仍是当前生效（旧）供货价，编辑页要显示「待审新价」：
        //   · pending_cost 与审核台同源（pendingCostOf：cost_pending{old,new} + sku_diff 每规格 old→new + pending_ack 基线摘要）；
        //   · 每个规格行始终带 cost_pending_old / cost_pending_new（无待审 = null），旧端忽略新增字段不受影响。
        $pendingCost = null;
        try {
            $pendingCost = \app\common\services\meishida\ProductMaterialPendingService::pendingCostOf($id);
        } catch (\Throwable $e) {
            // 回显失败不能静默：不返回待审信息 → 新端不会带基线标记，保存时也不会误撤待审；记告警便于排查
            \think\facade\Log::warning('MerchantProductRepository::detail pendingCostOf fail pid=' . $id . ' ' . $e->getMessage());
            $pendingCost = null;
        }
        $product['pending_cost'] = $pendingCost;
        $pendingByVid = [];
        foreach ((array)($pendingCost['sku_diff'] ?? []) as $pd) {
            $pendingByVid[(int)($pd['value_id'] ?? 0)] = $pd;
        }
        foreach ($product['attrValue'] as &$skuRow) {
            $pd = $pendingByVid[(int)($skuRow['value_id'] ?? 0)] ?? null;
            $skuRow['cost_pending_old'] = $pd ? round((float)$pd['old'], 2) : null;
            $skuRow['cost_pending_new'] = $pd ? round((float)$pd['new'], 2) : null;
        }
        unset($skuRow);

        // 2026-12-23 取消多档位价：档位数据不再下发（前端拿到空则按规格售价展示）
        $product['tier_prices'] = [];

        $frozenRow = Db::name(self::EXT_TABLE)->where('product_id', $id)->find() ?: [];
        // D-462 视频封面与冻品属性同表，独立字段下发
        $product['video_cover'] = (string)($frozenRow['video_cover'] ?? '');
        // D-464 单品参数（产品优势 / 适合门店 / 推荐做法）
        $product['product_params'] = [
            'advantage' => (string)($frozenRow['product_advantage'] ?? ''),
            'fit_store' => (string)($frozenRow['fit_store'] ?? ''),
            'recommend' => (string)($frozenRow['recommend_way'] ?? ''),
        ];
        // P0 审核状态（0草稿 1待审 2驳回 3已上架），供商户端展示与驳回原因回显
        $product['audit_status'] = isset($frozenRow['audit_status']) ? (int)$frozenRow['audit_status'] : null;
        $product['reject_reason'] = (string)($frozenRow['reject_reason'] ?? '');
        // P0-2 预包装合规字段（小程序发布页「包装与合规」回显/提交；1.0.273 5+2）
        // 外部 key：storage（映射 ext.storage_temp）、exec_standard、box_spec、shelf_life；同时保留 storage_temp 兼容旧端。
        // 旧数据 fallback：frozen_attrs 仍保留 storage_temp/exec_standard/box_spec/shelf_life（旧 1.0.272 端/旧页面可读）。
        $product['compliance'] = [
            'net_content' => (string)($frozenRow['net_content'] ?? ''),
            'shelf_life' => (string)($frozenRow['shelf_life'] ?? ''),
            'storage' => (string)($frozenRow['storage_temp'] ?? ''),
            'storage_temp' => (string)($frozenRow['storage_temp'] ?? ''),
            'exec_standard' => (string)($frozenRow['exec_standard'] ?? ''),
            'origin' => (string)($frozenRow['origin'] ?? ''),
            'is_import' => (int)($frozenRow['is_import'] ?? 0),
            'import_docs' => (string)($frozenRow['import_docs'] ?? ''),
            'producer' => (string)($frozenRow['producer'] ?? ''),
            'license_no' => (string)($frozenRow['license_no'] ?? ''),
            'packaging_image' => (string)($frozenRow['packaging_image'] ?? ''),
            'box_spec' => (string)($frozenRow['box_spec'] ?? ''),
        ];
        // DTO 顶层透传 box_spec（每件内装数；旧数据也回显）
        $product['box_spec'] = (string)($frozenRow['box_spec'] ?? '');
        // 1.0.274 P2：可编辑自定义规格标记（供小程序 edit 页把自定义规格识别为可编辑，旧非标仍只读）
        $product['custom_specs'] = self::decodeCustomSpecs($frozenRow['custom_specs'] ?? '');
        unset(
            $frozenRow['product_id'], $frozenRow['update_time'], $frozenRow['video_cover'],
            $frozenRow['product_advantage'], $frozenRow['fit_store'], $frozenRow['recommend_way'],
            $frozenRow['audit_status'], $frozenRow['reject_reason'],
            $frozenRow['net_content'], $frozenRow['origin'], $frozenRow['is_import'], $frozenRow['import_docs'],
            $frozenRow['producer'], $frozenRow['license_no'], $frozenRow['packaging_image']
        );
        // 兼容：frozen_attrs.custom_specs 同步为数组（旧字段面；主字段为顶层 custom_specs）
        $frozenRow['custom_specs'] = $product['custom_specs'];
        $product['frozen_attrs'] = $frozenRow;
        // D-454 商户店铺分类（店铺主页分类 tab 使用）
        $merCateIds = Db::name('store_product_cate')->where('product_id', $id)->where('mer_id', $merId)->column('mer_cate_id');
        $product['mer_cate_id'] = array_values(array_map('intval', $merCateIds));
        // D-458 商品详情（多行文本回读）
        $content = $this->existingContent($id);
        $product['content'] = $content ?? '';
        $product['content_text'] = $content !== null ? $this->contentToText($content) : '';
        return $product;
    }

    /** D-454 商家可选的店铺分类（staff 绑定商户；F-2：按 scoped 解析，不猜店） */
    public function categories(int $uid, int $merIdHint = 0): array
    {
        $merId = $this->resolveMerchantScope($uid, $merIdHint);
        $rows = Db::name('store_category')->where('mer_id', $merId)->where('is_show', 1)
            ->order('sort desc,store_category_id asc')
            ->field('store_category_id,pid,cate_name')->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int)$row['store_category_id'],
                'pid' => (int)$row['pid'],
                'name' => (string)$row['cate_name'],
            ];
        }
        return ['mer_id' => $merId, 'list' => $list];
    }

    public function lst(int $uid, array $params): array
    {
        // F-2（2026-12-20）：原 staff($uid, (int)($params['mer_id'] ?? 0)) 在缺省时按 role/id 取第一条绑定 → 多店串店；
        // 改为 fail-closed 解析：显式 mer_id > 唯一绑定 > 唯一店主店 > 400 MERCHANT_AMBIGUOUS，绝不静默挑一家。
        $merId = $this->resolveMerchantScope($uid, (int)($params['mer_id'] ?? 0));
        $page = max(1, (int)($params['page'] ?? 1));
        // 2026-12-21 分页：单次上限 50 -> 100（商户 400+ 件，小程序上拉按页加载；只改上限）
        $limit = min(100, max(1, (int)($params['limit'] ?? 20)));
        $keyword = trim((string)($params['keyword'] ?? ''));

        $build = function () use ($merId, $keyword) {
            $query = Db::name('store_product')->alias('p')->where('p.mer_id', $merId)->where('p.is_del', 0);
            if ($keyword !== '') $query->whereLike('p.store_name', '%' . $keyword . '%');
            return $query;
        };
        $count = (int)$build()->count();
        // P0 列表带出审核状态，商户端可区分「待审核/已驳回/在售/草稿」
        $list = $build()->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->order('p.product_id desc')->page($page, $limit)->field(
            'p.product_id,p.store_name,p.image,p.price,p.ot_price,p.stock,p.sales,p.is_show,p.status,p.spec_type,p.create_time,e.audit_status,e.reject_reason,e.audit_time'
        )->select()->toArray();
        // 2026-12-21 统计口径修复：概览 4 格 + 页面总数改用服务端全量聚合（tab_counts），
        // 不再让小程序拿「当前已加载的 50 件」逐条数（那是 42x 件里的 1/9，数字必然错）。
        // count = 服务端全量件数（与 tab_counts.all 同源；keyword 只影响列表行，见 tabCounts 注释）
        return ['count' => $count, 'list' => $list, 'mer_id' => $merId, 'tab_counts' => $this->tabCounts($merId)];
    }

    /**
     * 商户端商品管理「页签计数」（tab_counts）—— 概览 4 格 + 页面总数口径的唯一真源
     *
     * 2026-12-21 修：原商户端概览（在售 / 待审核 / 已驳回 / 库存预警）由小程序对
     * 「当前已加载的 50 件」逐条数出来，不是全量（mer40 实测页面显示 7 在售 / 32 待审，
     * 与数据库真实全量对不上）。现改为服务端一次聚合全量，商户端只负责展示。
     *
     * 口径（全部以当前商户 $merId 为范围，未删除 is_del=0）：
     *   on_sale   在售      = is_show=1 AND e.audit_status=3
     *   pending   待审核    = e.audit_status=1
     *   rejected  已驳回    = e.audit_status=2
     *   draft     草稿      = e.audit_status=0
     *   off_shelf 已下架    = e.audit_status=3 AND is_show=0
     *   all       全部      = is_del=0
     *   low_stock 库存预警  = stock <= 10（与小程序库存预警阈值 LOW_STOCK=10 一致）
     *
     * 四点必须写清的口径细节：
     *   1) 计数是「该商户全量」，**不做 keyword 过滤**：keyword 只是列表行的检索条件，
     *      概览数字不能跟着搜索词变（否则商户一搜就看到「全店只剩 1 件」）。
     *   2) 一次查询算完：单条 SELECT + SUM(CASE WHEN)，不按 tab 查 N 次。
     *   3) 固定走 Db::query() 原生 SQL：think-orm 在「无 where 条件的聚合」上 find() 会返回 null
     *      （平台端 V6ProductService::productTabCounts() 同坑同解）。表名用 Db::name()->getTable()
     *      取带前缀真表名，mer_id 走参数绑定，无外部输入拼接。
     *   4) 没有 ext 行的商品（历史脏数据）只计入 all，不混入任何审核态页签；
     *      生产 mer40 当前 no_ext = 0，因此 all = on_sale + pending + rejected + draft + off_shelf 可对账。
     */
    private function tabCounts(int $merId): array
    {
        $sql = 'SELECT
                    SUM(CASE WHEN p.is_del = 0 THEN 1 ELSE 0 END) AS all_c,
                    SUM(CASE WHEN p.is_del = 0 AND p.is_show = 1 AND e.audit_status = 3 THEN 1 ELSE 0 END) AS on_sale,
                    SUM(CASE WHEN p.is_del = 0 AND e.audit_status = 1 THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN p.is_del = 0 AND e.audit_status = 2 THEN 1 ELSE 0 END) AS rejected,
                    SUM(CASE WHEN p.is_del = 0 AND e.audit_status = 0 THEN 1 ELSE 0 END) AS draft,
                    SUM(CASE WHEN p.is_del = 0 AND e.audit_status = 3 AND p.is_show = 0 THEN 1 ELSE 0 END) AS off_shelf,
                    SUM(CASE WHEN p.is_del = 0 AND p.stock <= 10 THEN 1 ELSE 0 END) AS low_stock
                FROM ' . Db::name('store_product')->getTable() . ' p
                LEFT JOIN ' . Db::name('meishida_product_ext')->getTable() . ' e ON e.product_id = p.product_id
                WHERE p.mer_id = ?';
        $rows = Db::query($sql, [$merId]);
        $row = (is_array($rows) && isset($rows[0]) && is_array($rows[0])) ? $rows[0] : [];
        // 聚合查询一定返回 1 行；异常拿不到行时返回全 0（不抛错：列表页照常打开，前端也有本地兜底）
        return [
            'on_sale' => (int)($row['on_sale'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'rejected' => (int)($row['rejected'] ?? 0),
            'draft' => (int)($row['draft'] ?? 0),
            'off_shelf' => (int)($row['off_shelf'] ?? 0),
            'all' => (int)($row['all_c'] ?? 0),
            'low_stock' => (int)($row['low_stock'] ?? 0),
        ];
    }

    /**
     * F-1（2026-12-20）写路径 mer_id「唯一化」，取代原来的 staff($uid, 0, ...) 猜店。
     *
     * 取值优先级（fail-closed）：
     *   1. $merIdHint > 0（M6 = token 上下文；小程序 = 前端明确选中的店铺）
     *      → 只在该店校验 uid 的员工绑定/权限；不在绑定集合内 → 抛「您不是该商家的员工」（403 口径，不越权）。
     *   2. $merIdHint = 0 且该 uid 只有唯一有效绑定 → 沿用唯一那家（单店账号行为不变）。
     *   3. $merIdHint = 0 且该 uid 绑定多家 → 抛歧义（400 MERCHANT_AMBIGUOUS 文案），**绝不静默挑一家**。
     *      原来按 `order('role asc,id asc')` 取第一条：一账号多店时会把商品写进别家店。
     *
     * F-2（2026-12-20）：实现收敛到 resolveMerchantScope()，读写同一入口，避免两套口径再次漂移。
     *
     * @param int        $merIdHint 调用方给出的 mer_id（0 = 未指定）
     * @param bool|mixed $need      同 staff()：true / 能力码 / 权限码
     */
    private function resolveWriteMerId(int $uid, int $merIdHint, $need = false): int
    {
        return $this->resolveMerchantScope($uid, $merIdHint, $need);
    }

    /**
     * F-2（2026-12-20）旧链商户上下文 mer_id 解析（读写统一，fail-closed，**不再按 row 顺序猜店**）
     *
     * 取值优先级：
     *   1) $merIdHint > 0：调用方显式指定店铺 → 只在该店校验 uid 绑定与权限（不在绑定集合内 → 抛权属错误）。
     *   2) 该 uid 只有唯一有效绑定 → 该店（单店账号行为不变）。
     *   3) 多绑定且其中**恰好只有一家 is_owner=1** → 取店主店（即商户端「token 店」；原来取 id 最小行 → 串到别家店）。
     *   4) 仍无法唯一确定（多店但都不是店主 / 有多家店主）→ 400「MERCHANT_AMBIGUOUS」，绝不静默挑一家。
     *
     * 安全性质：四个分支最终都必须通过 staff($uid, $merId, $need) 的绑定 + 权限校验，
     * 因此不可能读写落到「uid 未绑定的店铺」；分支 3 只是把原本误报 400 的唯一可判定场景收敛到用户自己的店。
     */
    public function resolveMerchantScope(int $uid, int $merIdHint = 0, $need = false): int
    {
        if ($merIdHint > 0) {
            return (int)$this->staff($uid, $merIdHint, $need)['mer_id'];
        }
        $rows = Db::name(self::STAFF_TABLE)->where('uid', $uid)->where('is_del', 0)
            ->field('mer_id,role,is_owner')->select()->toArray();
        $mers = [];
        foreach ($rows as $r) {
            $m = (int)($r['mer_id'] ?? 0);
            if ($m > 0 && !isset($mers[$m])) $mers[$m] = $r;
        }
        if (count($mers) === 1) {
            return (int)$this->staff($uid, (int)array_key_first($mers), $need)['mer_id'];
        }
        if (count($mers) > 1) {
            $owners = [];
            foreach ($mers as $m => $r) {
                if ((int)($r['is_owner'] ?? 0) === 1) $owners[] = (int)$m;
            }
            if (count($owners) === 1) {
                return (int)$this->staff($uid, $owners[0], $need)['mer_id'];
            }
            throw new ValidateException('当前账号绑定多家店铺，请在品牌端选择店铺后重试（MERCHANT_AMBIGUOUS）');
        }
        // 无绑定：沿用 staff() 的「您不是该商家的员工」口径（fail-closed）
        return (int)$this->staff($uid, 0, $need)['mer_id'];
    }

    /**
     * F-2：旧链 controller 统一入口 —— 解析商户上下文并返回带权限校验的 staff 行。
     */
    public function scopedStaffRow(int $uid, int $merIdHint = 0, $need = false): array
    {
        $merId = $this->resolveMerchantScope($uid, $merIdHint);
        return $this->staff($uid, $merId, $need);
    }

    /**
     * F-2：以「对象自身归属店」（商品行）为权威的 staff 行；
     * 商品不存在 / uid 不在该店绑定集合内 → 统一抛权属错误（fail-closed，不泄漏商品是否存在）。
     */
    public function productScopedStaff(int $uid, int $productId, $need = false): array
    {
        try {
            return $this->staff($uid, $this->productOwnMerId((int)$productId), $need);
        } catch (ValidateException $e) {
            // 「商品不存在」与「uid 不是该店员工」统一同一文案：防止按 product_id 递增遍历探测商品是否存在
            $msg = $e->getMessage();
            if ($msg === '商品不存在或无权操作' || $msg === '您不是该商家的员工') {
                throw new ValidateException('商品不存在或无权操作');
            }
            throw $e; // 权限码文案（只读员工 / 无该权限）保留原样，便于前端提示
        }
    }

    /**
     * F-1/F-2：商品自身归属店（商品行是唯一权威租户，不可被猜）；不存在 → 统一 400「商品不存在或无权操作」。
     */
    private function productOwnMerId(int $productId): int
    {
        $merId = (int)(Db::name('store_product')->where('product_id', $productId)
            ->where('is_del', 0)->value('mer_id') ?? 0);
        if ($merId <= 0) {
            throw new ValidateException('商品不存在或无权操作');
        }
        return $merId;
    }

    /**
     * F-1（2026-12-20）写操作 mer_id：以「商品自身归属店」为唯一权威（商品行不可能是别人的）。
     * 商品不存在 → 沿用原文案「商品不存在或无权操作」；uid 不在该店绑定集合内 → staff() 抛权属错误。
     */
    private function productWriteMerId(int $uid, int $productId, $need = false): int
    {
        return (int)$this->productScopedStaff($uid, $productId, $need)['mer_id'];
    }

    private function owned(int $merId, int $id): array
    {
        $product = Db::name('store_product')->where('product_id', $id)->where('is_del', 0)->find();
        if (!$product || (int)$product['mer_id'] !== $merId) {
            throw new ValidateException('商品不存在或无权操作');
        }
        return $product;
    }

    /**
     * 商户保存入口（小程序 /api/meishida/merchant/product/{create,update}，以及 m6 发布服务复用本仓储）：
     * 本次提交的 attrValue[] 每行「售卖单位 / 包装规格」必填。只看本次 payload，不查库、不扫存量。
     */
    private function assertSubmittedSkuRequired(array $payload): void
    {
        if (!isset($payload['attrValue']) || !is_array($payload['attrValue'])) {
            return;
        }
        // 规格级两列是否已上（未上时写侧不落这两列，沿用旧行为，不因无法落库的字段拒绝整单）
        if (!SkuUnitService::available()) {
            return;
        }
        $errors = [];
        foreach (array_values($payload['attrValue']) as $i => $row) {
            $row = is_array($row) ? $row : [];
            $label = SkuNameService::rowLabel((int)$i);
            if (SkuUnitService::clean($row['unit'] ?? '', SkuUnitService::UNIT_MAX) === '') {
                $errors[] = $label . '售卖单位不能为空';
            }
            if (SkuUnitService::clean($row['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX) === '') {
                $errors[] = $label . '包装规格不能为空';
            }
        }
        if ($errors) {
            throw new ValidateException('参数校验未通过：' . implode('；', $errors));
        }
    }

    private function normalizeProductParams(array $payload, int $merId, int $id = 0): array
    {
        $params = $payload;
        $params['mer_id'] = $merId;
        $params['is_gift_bag'] = 0;
        $params['status'] = 1;
        $params['mer_status'] = 1;
        $params['rate'] = 5;
        $params['admin_info'] = [];
        $params['is_copy'] = 0;
        $params['content'] = $this->contentHtml($payload, $id);
        $params['params'] = is_array($params['params'] ?? null) ? $params['params'] : [];
        $params['mer_labels'] = is_array($params['mer_labels'] ?? null) ? $params['mer_labels'] : [];
        $params['good_ids'] = is_array($params['good_ids'] ?? null) ? $params['good_ids'] : [];
        $params['price_negotiable_text'] = is_array($params['price_negotiable_text'] ?? null) ? $params['price_negotiable_text'] : [];
        $params['mer_cate_id'] = is_array($params['mer_cate_id'] ?? null) ? $params['mer_cate_id'] : [];
        $params['slider_image'] = is_array($params['slider_image'] ?? null) ? $params['slider_image'] : [];
        $params['attr'] = is_array($params['attr'] ?? null) ? $params['attr'] : [];
        $params['attrValue'] = is_array($params['attrValue'] ?? null) ? $params['attrValue'] : [];
        $params['spec_type'] = (int)($params['spec_type'] ?? 0);
        $params['type'] = (int)($params['type'] ?? 0);
        // 编辑保持现有上下架状态（上架/下架走独立接口，避免改详情把已上架商品下线）
        $params['is_show'] = $id > 0
            ? (int)Db::name('store_product')->where('product_id', $id)->value('is_show')
            : (int)($payload['is_show'] ?? 0);
        // P1-1 商品分类 v3：生产 eb_store_product 只有 cate_code 列（无 cate_l1/l2），
        // 二级编码落 cate_code；一级用 msd_cate_def.parent_code 反查校验，不新增列。
        if (array_key_exists('cate_code', $payload) || array_key_exists('cate_l1_code', $payload) || array_key_exists('cate_l2_code', $payload)) {
            $cateCode = $this->normalizeCateCode($payload);
            // 三个键都为空（旧分类链路/降级）视为「未提交分类编码」，保留库中原值，避免误清
            if ($cateCode !== null) $params['cate_code'] = $cateCode;
        }
        // 2026-12-29 分类树重建兼容（小程序「存草稿」报「平台分类不存在或不可用」）：
        //   小程序 cate-v3.js 把 v3 码回填成旧 cate_id 时取的是映射表里 id 最小的旧行（如 1302 → 29「鸭肉」，
        //   12-27 重建后已 is_show=0；当前启用的是 143「鸭分割件」）→ checkParams 判 cate_id 不可用整单失败。
        //   以 v3 cate_code 为真源：提交的 cate_id 为空或不是启用中的平台类目时，改用 cateMap() 映射到的启用旧类目。
        $fixCode = trim((string)($params['cate_code'] ?? ''));
        if ($fixCode !== '') {
            $fixOld = (int)($params['cate_id'] ?? 0);
            $agentCls = \app\common\services\meishida\ProductAgentService::class;
            if ($fixOld <= 0 || $agentCls::platformCategoryRow($fixOld) === null) {
                $fixMap = $agentCls::cateMap();
                if (!empty($fixMap[$fixCode])) {
                    $params['cate_id'] = (int)$fixMap[$fixCode];
                }
            }
        }
        if (isset($params['delivery_way']) && is_array($params['delivery_way'])) {
            $params['delivery_way'] = implode(',', array_values(array_unique(array_map('intval', $params['delivery_way']))));
        }
        $params['delivery_way'] = '3'; // 2026-12-27：先只支持同城配送
        $params['delivery_free'] = (int)($params['delivery_free'] ?? 1);
        $params['temp_id'] = (int)($params['temp_id'] ?? 0);
        $params['pay_limit'] = (int)($params['pay_limit'] ?? 0);
        // P0-3：图片列归一（历史/旧端会把 image/slider_image/规格图写成 JSON 数组串 → 统一成单图 URL / 逗号串）
        $params['image'] = ProductPublishGuardService::normalizeImageValue($params['image'] ?? '');
        $params['slider_image'] = ProductPublishGuardService::parseImageList($params['slider_image'] ?? []);
        // P0-3：起批量默认 1（不再落库 0；未提交时保留库中原值）
        $curOnceMin = 0;
        if ($id > 0) {
            $curOnceMin = (int)Db::name('store_product')->where('product_id', $id)->value('once_min_count');
        }
        $params['once_min_count'] = max(1, (int)($params['once_min_count'] ?? ($curOnceMin > 0 ? $curOnceMin : 1)));
        $params['is_price_negotiable'] = (int)($params['is_price_negotiable'] ?? 0);
        // 1.0.274 P1：销售单位统一安全校验（商户 create/update 与 admin 同口径：常用单位或自定义 1–8 字；
        // 兼容旧单位 件/箱/袋/包/盒/瓶；空值默认「件」；禁空格/HTML/<>/控制字符/emoji）
        $params['unit_name'] = trim((string)($params['unit_name'] ?? ''));
        if ($params['unit_name'] === '') {
            $params['unit_name'] = '件';
        }
        if (!self::isValidUnitName($params['unit_name'])) {
            throw new ValidateException('销售单位支持常用单位或自定义（1–8 字，不能含空格、HTML 或特殊符号）');
        }
        $params['keyword'] = $params['keyword'] ?? '';
        $params['store_info'] = $params['store_info'] ?? '';
        $params['extension_type'] = (int)($params['extension_type'] ?? 0);
        $params['auto_on_time'] = $params['auto_on_time'] ?? '';
        $params['auto_off_time'] = $params['auto_off_time'] ?? '';
        $params['video_link'] = $this->validateVideo($params['video_link'] ?? '');

        foreach ($params['attrValue'] as &$item) {
            $item['price'] = (float)($item['price'] ?? 0);
            $item['ot_price'] = (float)($item['ot_price'] ?? $item['price']);
            $item['cost'] = (float)($item['cost'] ?? 0);
            $item['stock'] = (int)($item['stock'] ?? 0);
            // P0-3：规格图归一（JSON 数组串 → 单张 URL）
            $item['image'] = ProductPublishGuardService::normalizeImageValue($item['image'] ?? '');
            $item['bar_code'] = $item['bar_code'] ?? '';
            $item['weight'] = $item['weight'] ?? 0;
            $item['volume'] = $item['volume'] ?? 0;
            $item['is_default_select'] = (int)($item['is_default_select'] ?? 0);
            $item['is_show'] = (int)($item['is_show'] ?? 1);
            $item['svip_price'] = $item['svip_price'] ?? 0;
            $item['extension_one'] = $item['extension_one'] ?? 0;
            $item['extension_two'] = $item['extension_two'] ?? 0;
            $item['library_id'] = $item['library_id'] ?? 0;
            $item['bar_code_number'] = $item['bar_code_number'] ?? '';
            $item['detail'] = is_array($item['detail'] ?? null) ? $item['detail'] : [];
        }
        unset($item);
        return $params;
    }

    /** P0 审核状态落库：eb_meishida_product_ext upsert（表按 product_id 一商品一行） */
    private function saveAuditStatus(int $productId, int $status, array $extra = []): void
    {
        // 2026-12-21：本仓的「已通过」均为商户自助/免审核自动通过（平台人工审核走 V6ProductWriteService），
        //   统一标记 audit_admin_id=0 + 姓名「系统自动」，避免前端把自动通过与「历史数据（NULL）」混为一谈。
        if ($status === self::AUDIT_APPROVED && !array_key_exists('audit_admin_name', $extra)) {
            $extra = array_merge($extra, ProductAuditOperatorService::systemColumns());
        }
        $row = array_merge(['audit_status' => $status], $extra);
        $exists = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        if ($exists) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($row);
        } else {
            Db::name(self::EXT_TABLE)->insert(array_merge(['product_id' => $productId], $row));
        }
    }

    /** P0-3：保存/提交后自动重算质量分（失败只记日志，不影响保存） */
    private function recalcQuality(int $productId): void
    {
        if ($productId <= 0) {
            return;
        }
        try {
            app()->make(\app\common\services\meishida\QualityScoreService::class)->recalc($productId);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('merchant product quality recalc fail pid=' . $productId . ': ' . $e->getMessage());
        }
    }

    /**
     * 是否「已审核通过」：audit_status=3 且 audit_time 非空。
     * 不能用 audit_status=3 单独判定：ext 行历史默认值是 3，未审核过的新行也会是 3。
     */
    private function approvedAudit(array $ext): bool
    {
        return $ext !== []
            && (int)($ext['audit_status'] ?? -1) === self::AUDIT_APPROVED
            && !empty($ext['audit_time']);
    }

    /**
     * P1-1 分类 v3 编码规范化：优先 cate_l2_code，其次 cate_code；只保留二级编码。
     * 用 msd_cate_def 反查父级校验层级；表未部署时退化为格式校验，不阻断保存。
     */
    private function normalizeCateCode(array $payload): ?string
    {
        $l2 = trim((string)($payload['cate_l2_code'] ?? ''));
        if ($l2 === '') $l2 = trim((string)($payload['cate_code'] ?? ''));
        if ($l2 === '') return null;
        if (!preg_match('/^\d{4}$/', $l2)) {
            throw new ValidateException('商品分类编码格式错误（应为 4 位数字，如 1101）');
        }
        $l1 = trim((string)($payload['cate_l1_code'] ?? ''));
        try {
            $row = Db::table('msd_cate_def')->where('code', $l2)->where('tier', 2)->find();
        } catch (\Throwable $e) {
            return $l2; // 分类体系 v3 未部署的环境：保留编码即可，部署清单要求生产已灌数据
        }
        if (!$row) {
            throw new ValidateException('商品分类不存在，请重新选择分类');
        }
        if ((int)($row['status'] ?? 1) !== 1) {
            throw new ValidateException('该商品分类已停用，请重新选择分类');
        }
        if ($l1 !== '' && (string)$row['parent_code'] !== $l1) {
            throw new ValidateException('商品分类一级/二级不匹配，请重新选择分类');
        }
        return (string)$row['code'];
    }

    /** 图片列统一成数组比较（兼容 JSON 数组与逗号串两种历史写法） */
    private function imageList($value): array
    {
        if (is_array($value)) {
            $arr = $value;
        } else {
            $str = trim((string)$value);
            $arr = $str === '' ? [] : (json_decode($str, true) ?: explode(',', $str));
        }
        $out = [];
        foreach ((array)$arr as $item) {
            $item = trim((string)$item);
            if ($item !== '') $out[] = $item;
        }
        return $out;
    }

    /**
     * 规格分组归一：[维度名 => [值a, 值b…]]（值去空、排序）。
     * 同时吃 payload 结构（attr/attrs：attr_name|value + attr_values|detail）与 DB 行（attr_name + attr_values）。
     */
    private function attrGroups(array $attr): array
    {
        $groups = [];
        foreach ($attr as $row) {
            if (!is_array($row)) continue;
            $name = trim((string)($row['attr_name'] ?? $row['value'] ?? ''));
            if ($name === '') continue;
            if (isset($row['attr_values'])) {
                $values = explode('-!-', (string)$row['attr_values']);
            } elseif (isset($row['detail']) && is_array($row['detail'])) {
                $values = [];
                foreach ($row['detail'] as $detail) {
                    $values[] = is_array($detail) ? (string)($detail['value'] ?? '') : (string)$detail;
                }
            } else {
                $values = [];
            }
            $values = array_values(array_filter(array_map('trim', array_map('strval', $values)), 'strlen'));
            sort($values);
            $groups[$name] = $values;
        }
        ksort($groups);
        return $groups;
    }

    /** 规格结构签名：组名 + 规格值（排序后），不含价格/库存；payload 与 DB 两种结构统一 */
    private function attrSignature(array $attr): string
    {
        $groups = [];
        foreach ($this->attrGroups($attr) as $name => $values) {
            $groups[$name] = implode(',', $values);
        }
        return (string)json_encode($groups, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 规格「形状」签名：维度名 + 每个维度的值个数，**不含值文本**。
     *
     * 2026-12-23 老板口径：改规格名（含多维度里第一维度的值标签）属于经营信息，不下架重审；
     * 只有增删维度、增删规格值（形状变了）才算规格结构变更，仍走既有的「下架转待审」旧路径。
     * 值文本改名时 attrSignature() 会变、attrShape() 不变 —— 两者的差异就是「纯改名」的判据。
     */
    private function attrShape(array $attr): string
    {
        $shape = [];
        foreach ($this->attrGroups($attr) as $name => $values) {
            $shape[$name] = count(array_unique($values));
        }
        return (string)json_encode($shape, JSON_UNESCAPED_UNICODE);
    }

    /**
     * P0-3 内容变更检测：命中即需重新审核。
     * 免审（不在此方法内）：售价/划线价/供货价/库存/档位价/起批量/限购/配送方式/排序。
     * 2026-12-23 老板口径追加免审（经营信息，改了下架不了）：规格名（含多维度第一维度的值标签）、
     *   售卖单位 unit_name、包装规格 box_spec。商品名/分类/合规资料等仍按原判。
     */
    private function contentChanged(array $payload, array $product, array $ext, array $attrRows, string $contentBefore): bool
    {
        $same = function ($a, $b) {
            return trim((string)$a) === trim((string)$b);
        };
        // 基础内容字段
        // 2026-12-23：unit_name（售卖单位）从「内容变更」里摘出来 —— 老板口径「改单位不下架重审」，
        // 它是经营信息（按件/箱/包卖），改它不影响商品是什么、也不改合规资料。
        foreach (['store_name', 'store_info', 'keyword', 'video_link'] as $key) {
            if (!array_key_exists($key, $payload)) continue;
            if (!$same($product[$key] ?? '', $payload[$key])) return true;
        }
        if (array_key_exists('cate_id', $payload) && (int)($product['cate_id'] ?? 0) !== (int)$payload['cate_id']) {
            return true;
        }
        // 分类 v3 编码（列不存在/未提交编码时跳过；空编码不清空，见 normalizeCateCode）
        $payloadCateCode = trim((string)($payload['cate_l2_code'] ?? ''));
        if ($payloadCateCode === '') $payloadCateCode = trim((string)($payload['cate_code'] ?? ''));
        if ($payloadCateCode !== '' && !$same($product['cate_code'] ?? '', $payloadCateCode)) {
            return true;
        }
        // 主图 / 轮播图：2026-12-20 13:35 老板拍板「主图/图集免平台审核、保存即生效」，
        // 因此**不再**作为「内容变更」触发复审；图片本身在主表直接写库 + safeSync 回刷 SPU。
        // （历史行为：图片会触发 reaudit → 在售商品进双轨待审区，C 端继续显示旧图，本次口径已废除此行为。）
        // 商品详情（纯文本口径比较，避免 HTML 差异误判）
        if (array_key_exists('content_text', $payload)) {
            if (!$same($contentBefore, $this->trimContentLines((string)$payload['content_text']))) return true;
        }
        // 规格结构（组名/规格值；仅改价改库存不触发）
        // 2026-12-23 老板口径：值标签改名（含多维度第一维度的值标签）是经营信息 → 不下架重审。
        // 判据用 attrShape()（维度名 + 每个维度的值个数）：增删维度/增删规格值才算结构变更，
        // 纯改名时形状不变 → 不转复审；attrSignature() 仍保留给「平台受限编辑」等需要逐值比对的场景。
        if (array_key_exists('attr', $payload) && $this->attrShape((array)$payload['attr']) !== $this->attrShape($attrRows)) {
            return true;
        }
        if (array_key_exists('spec_type', $payload) && (int)($product['spec_type'] ?? 0) !== (int)$payload['spec_type']) {
            return true;
        }
        // 冻品/合规属性
        if (isset($payload['frozen_attrs']) && is_array($payload['frozen_attrs'])) {
            foreach (self::FROZEN_FIELDS as $key => $_maxLength) {
                // 包装规格（箱规）是经营信息：改它不下架重审（与 compliance.box_spec 同口径）
                if ($key === 'box_spec') continue;
                if (!array_key_exists($key, $payload['frozen_attrs'])) continue;
                if (!$same($ext[$key] ?? '', $payload['frozen_attrs'][$key])) return true;
            }
        }
        // P0-2 预包装合规字段变更（5+2：净含量/保质期/贮存条件/产地/生产商/SC/执行标准/包装图/箱规；选填项仍留痕）→ 转复审
        if (isset($payload['compliance']) && is_array($payload['compliance'])) {
            $compIn = $payload['compliance'];
            // 旧 key storage_temp 归一；兼容顶层（直接调用 repository 的场景）
            if (!array_key_exists('storage', $compIn) && array_key_exists('storage_temp', $compIn)) {
                $compIn['storage'] = $compIn['storage_temp'];
            }
            foreach (self::COMPLIANCE_FIELDS as $key => $_maxLength) {
                // 2026-12-23 老板口径：包装规格（box_spec / 箱规）属经营信息 → 改它不重审；
                // 其余合规字段（净含量/保质期/储存条件/产地/生产商/SC/执行标准/包装图/进口单证）保持原判。
                if ($key === 'box_spec') continue;
                if (!array_key_exists($key, $compIn)) {
                    if (!array_key_exists($key, $payload)) continue;
                    $compIn[$key] = $payload[$key];
                }
                $column = $this->complianceColumn($key);
                $new = $key === 'is_import' ? (int)$compIn[$key] : (string)$compIn[$key];
                $old = $key === 'is_import' ? (int)($ext[$column] ?? 0) : (string)($ext[$column] ?? '');
                if ($new !== $old) return true;
            }
        }
        // 视频封面
        if (array_key_exists('video_cover', $payload) && !$same($ext['video_cover'] ?? '', $payload['video_cover'])) {
            return true;
        }
        // 商品参数（产品优势 / 适合门店 / 推荐做法）
        if (isset($payload['product_params']) && is_array($payload['product_params'])) {
            $map = ['advantage' => 'product_advantage', 'fit_store' => 'fit_store', 'recommend' => 'recommend_way'];
            foreach ($map as $key => $column) {
                if (!array_key_exists($key, $payload['product_params'])) continue;
                if (!$same($ext[$column] ?? '', $payload['product_params'][$key])) return true;
            }
        }
        return false;
    }

    /**
     * 资料变更 → 「是否重审 / 是否走双轨 / 落库后的审核态与上下架」的唯一判定（纯函数，不碰 DB）。
     *
     * 2026-12-23 抽出来的两个目的：
     *   ① 口径只写一处（改规则改这里），updateProduct() 只按结果落库；
     *   ② 断言脚本用反射直接复跑同一套判定，不必在测试里另写一份「判断」。
     *
     * 本方法同时负责：
     *   - 规格结构变更（增删维度/增删规格值 = attrShape 变了）→ 不做双轨，仍走「下架转待审」旧路径；
     *   - 免审核开关关闭（!auditRequired）→ 内容变更不重审、不下架，保持已通过（keep_approved）；
     *   - 与落库结果一致的 audit_after / is_show_after。
     *
     * @return array{live:bool,approved:bool,reaudit:bool,structure_changed:bool,use_pending:bool,keep_approved:bool,audit_after:int|null,is_show_after:int}
     */
    private function auditDecision(array $payload, array $product, array $ext, array $attrRows,
                                    string $contentBefore, bool $auditRequired, bool $pendingSupported): array
    {
        $live = (int)($product['is_show'] ?? 0) === 1;
        $approved = $this->approvedAudit($ext) || $live;
        $changed = $approved && $this->contentChanged($payload, $product, $ext, $attrRows, $contentBefore);
        // 规格结构变更不做双轨：结构差异无法逐字段并排审核，且 SKU 行是 C 端交易真源，误挡会直接挂单；
        // 这类变更仍走「下架转待审」旧路径（见 05-未做与风险）。
        // 2026-12-23：纯值标签改名（attrShape 未变）不再算结构变更 —— 这正是「改规格名被下架」的修复点。
        $structureChanged = false;
        if ($changed) {
            if (array_key_exists('attr', $payload)
                && $this->attrShape((array)$payload['attr']) !== $this->attrShape($attrRows)) {
                $structureChanged = true;
            }
            if (array_key_exists('spec_type', $payload)
                && (int)($product['spec_type'] ?? 0) !== (int)$payload['spec_type']) {
                $structureChanged = true;
            }
        }
        // 2026-12-27 老板口径：资料变更商户自行修改即可，保存即生效；只有供货价需要平台审核。
        // 老链（小程序 / 草稿全量保存）同样不再对内容变更触发复核或待审区（供货价另由 splitCostForPendingLegacy 写入待审区）。
        $usePending = false;
        $keepApproved = $changed && !$auditRequired;
        $reaudit = false;
        $auditAfter = $keepApproved
            ? self::AUDIT_APPROVED
            : (isset($ext['audit_status']) ? (int)$ext['audit_status'] : null);
        $isShowAfter = (int)($product['is_show'] ?? 0);
        return [
            'live' => $live,
            'approved' => $approved,
            'reaudit' => $reaudit,
            'structure_changed' => $structureChanged,
            'use_pending' => $usePending,
            'keep_approved' => $keepApproved,
            'audit_after' => $auditAfter,
            'is_show_after' => $isShowAfter,
            'content_changed' => $changed,
        ];
    }

    private function validateVideo($value): string
    {
        $value = trim((string)$value);
        if ($value === '') return '';
        if (mb_strlen($value) > 255) throw new ValidateException('视频地址过长');
        if (!preg_match('#^(https?://|/)#i', $value)) throw new ValidateException('视频地址格式错误');
        return $value;
    }

    /**
     * 档位价全量替换：按 SKU 校验，≤3 档、单档折扣≤15%，版本号全局递增
     */
    /**
     * 2026-12-16 按件数档位价（去四类客户分级）：
     *  - 每 SKU 必填「起订 1 件」档，价格 = 对外批发价（=SKU price），由本方法自动生成；
     *  - 可选最多 2 个更多件数档（min_qty>1，件数自定义、递增、不重复）；每档 ≥ 成本价（供货价）；
     *  - 不再校验 85% 折扣（低于售价 85% 仅前端提示，不拦）；
     *  - 兼容旧客户端/旧后台提交的四类客户 payload：仅取 restaurant 基线可选的 2/3 档，其余类型忽略；
     *    1 件档始终以 SKU price（对外批发价）为准。
     */
    /**
     * 2026-12-23 老板拍板取消多档位价：本方法保留签名但不再写 eb_product_tier_price。
     * 老客户端/旧后台仍会提交 tier_prices，一律忽略、不报错，并累积一条说明供 pullTierWarnings() 取走。
     * 历史档位数据（1043 行 / 616 个商品）保留归档，不物理删除。
     */
    private function saveTiers(int $productId, array $tiers, bool $forceTier = false): void
    {
        if (!$tiers) return;
        $this->tierWarnings[] = '已取消多档位价：本次提交的 ' . count($tiers) . ' 条档位价已忽略，商品按各规格售价对外';
    }

    /**
     * 取走 saveTiers 期间累积的「已忽略档位」说明（取一次即清空，避免串到下一次保存）。
     * @return string[]
     */
    public function pullTierWarnings(): array
    {
        $out = array_values(array_unique($this->tierWarnings));
        $this->tierWarnings = [];
        return $out;
    }

    /**
     * 2026-12-23 取消多档位价：不再回写/清理 eb_product_tier_price（历史数据保留归档，不做物理删除）。
     */
    private function syncTier1(int $productId): void
    {
    }

    private function saveFrozen(int $productId, array $attrs): void
    {
        $row = [];
        foreach (self::FROZEN_FIELDS as $key => $maxLength) {
            if (!array_key_exists($key, $attrs)) continue;
            $value = trim((string)$attrs[$key]);
            if (mb_strlen($value) > $maxLength) throw new ValidateException('冻品属性过长：' . $key);
            $row[$key] = $value;
        }
        if (!$row) return;
        $exists = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        if ($exists) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($row);
        } else {
            $row['product_id'] = $productId;
            Db::name(self::EXT_TABLE)->insert($row);
        }
    }

    // ---------------- 1.0.274 P2：自定义规格可编辑标记（ext.custom_specs） ----------------

    /**
     * 当前商品的规格值清单（eb_store_product_attr.attr_values 按 -!- 拆分；单规格/无规格返回 []）。
     * 用于把 custom_specs 标记限定在「当前确为规格值」的范围内，规格删除后标记自动失效。
     */
    private function currentSpecValues(int $productId): array
    {
        $rows = Db::name('store_product_attr')->where('product_id', $productId)->column('attr_values');
        $out = [];
        foreach ($rows as $raw) {
            foreach (explode('-!-', (string)$raw) as $v) {
                $v = trim($v);
                if ($v !== '') $out[$v] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * 读取 ext.custom_specs（JSON 数组字符串/数组；非法/空/列缺失 → []）。
     * 只做解码 + 安全过滤（2–8 字、允许字符、排除预设），不校验是否仍为当前规格值。
     */
    public static function decodeCustomSpecs($raw): array
    {
        if (is_array($raw)) {
            $list = $raw;
        } else {
            $raw = trim((string)$raw);
            if ($raw === '') return [];
            $decoded = json_decode($raw, true);
            $list = is_array($decoded) ? $decoded : [];
        }
        $out = [];
        foreach ($list as $v) {
            if (!is_scalar($v)) continue;
            $v = trim((string)$v);
            if ($v === '' || in_array($v, $out, true) || in_array($v, self::CUSTOM_SPEC_PRESETS, true)) continue;
            if (mb_strlen($v) < self::CUSTOM_SPEC_MIN_LEN || mb_strlen($v) > self::CUSTOM_SPEC_MAX_LEN) continue;
            if (!preg_match(self::CUSTOM_SPEC_PATTERN, $v)) continue;
            $out[] = $v;
            if (count($out) >= self::CUSTOM_SPEC_MAX) break;
        }
        return $out;
    }

    /**
     * 生成合法的自定义规格标记清单：仅保留「在当前规格值中 + 2–8 字 + 安全字符 + 非预设」的值，去重、限量。
     * 非法/已不存在的值静默丢弃（标记是元数据，不因它阻断商品保存）。
     */
    private function filterCustomSpecs($raw, array $specValues): array
    {
        $candidates = self::decodeCustomSpecs($raw);
        if (!$candidates || !$specValues) return [];
        $allow = array_flip(array_map('strval', $specValues));
        $out = [];
        foreach ($candidates as $v) {
            if (isset($allow[$v])) $out[] = $v;
            if (count($out) >= self::CUSTOM_SPEC_MAX) break;
        }
        return $out;
    }

    /**
     * 写 ext.custom_specs（JSON 数组；空 → ''）。列缺失（DDL 未执行）时记录 warning 并静默跳过，
     * 保证后端代码可先于 DDL 部署/回滚时不阻断商品保存（退化为旧行为：自定义规格只读）。
     */
    private function saveCustomSpecs(int $productId, array $list): void
    {
        $clean = self::decodeCustomSpecs($list);
        $json = $clean ? json_encode(array_values($clean), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        try {
            $exists = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
            if ($exists) {
                Db::name(self::EXT_TABLE)->where('product_id', $productId)->update(['custom_specs' => $json]);
            } else {
                Db::name(self::EXT_TABLE)->insert(['product_id' => $productId, 'custom_specs' => $json]);
            }
        } catch (\Throwable $e) {
            \think\facade\Log::warning('custom_specs save skipped pid=' . $productId . ': ' . $e->getMessage());
        }
    }

    /**
     * 保存路径解析（商户 create/update）：
     * - 显式提交 custom_specs（payload.custom_specs 或 payload.frozen_attrs.custom_specs）→ 过滤后覆盖；
     * - 未提交（旧 1.0.273 端/旧页面/仅改价）→ 保留库中旧标记 ∩ 当前规格值（不新增标记，旧非标不误判）；
     * - 单规格（无规格值）→ 清空；
     * - 仅当 create 或值有变化时写库。
     */
    private function saveCustomSpecsForProduct(int $productId, array $payload, bool $isCreate = false): void
    {
        $specValues = $this->currentSpecValues($productId);
        $ext = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find() ?: [];
        $stored = self::decodeCustomSpecs($ext['custom_specs'] ?? '');
        $explicit = null;
        if (array_key_exists('custom_specs', $payload)) {
            $explicit = $payload['custom_specs'];
        } elseif (isset($payload['frozen_attrs']) && is_array($payload['frozen_attrs']) && array_key_exists('custom_specs', $payload['frozen_attrs'])) {
            $explicit = $payload['frozen_attrs']['custom_specs'];
        }
        $base = $explicit !== null ? $explicit : ($isCreate ? [] : $stored);
        $out = $this->filterCustomSpecs($base, $specValues);
        if ($isCreate || $out !== $stored) {
            $this->saveCustomSpecs($productId, $out);
        }
    }

    /** 外部合规 key → ext 列（storage → storage_temp；其余同名） */
    private function complianceColumn(string $key): string
    {
        return self::COMPLIANCE_COLUMN_MAP[$key] ?? $key;
    }

    /**
     * 归一普通保存/更新 payload 的合规输入（1.0.273 5+2）：
     * - compliance 对象 + 顶层兼容键 + frozen_attrs 旧键（storage_temp/exec_standard/shelf_life/box_spec）；
     * - 新端键（storage/exec_standard/box_spec/shelf_life）优先；仅旧端 frozen_attrs.storage_temp 时回填 storage；
     * - box_spec：compliance.box_spec > 顶层 box_spec > frozen_attrs.box_spec。
     */
    private function normalizeCompliancePayload(array $payload): array
    {
        $comp = (isset($payload['compliance']) && is_array($payload['compliance'])) ? $payload['compliance'] : [];
        foreach (['net_content', 'shelf_life', 'origin', 'producer', 'license_no', 'packaging_image', 'import_docs', 'is_import', 'storage', 'storage_temp', 'exec_standard', 'box_spec'] as $k) {
            if (!array_key_exists($k, $comp) && array_key_exists($k, $payload)) {
                $comp[$k] = $payload[$k];
            }
        }
        $frozen = (isset($payload['frozen_attrs']) && is_array($payload['frozen_attrs'])) ? $payload['frozen_attrs'] : [];
        // 旧端/旧入口回填 storage（无新键 storage 时）：compliance.storage_temp → frozen_attrs.storage_temp
        if (!array_key_exists('storage', $comp)) {
            if (array_key_exists('storage_temp', $comp)) {
                $comp['storage'] = $comp['storage_temp'];
            } elseif (array_key_exists('storage_temp', $frozen)) {
                $comp['storage'] = $frozen['storage_temp'];
            }
        }
        if (!array_key_exists('exec_standard', $comp) && array_key_exists('exec_standard', $frozen)) {
            $comp['exec_standard'] = $frozen['exec_standard'];
        }
        if (!array_key_exists('box_spec', $comp)) {
            if (array_key_exists('box_spec', $payload)) {
                $comp['box_spec'] = $payload['box_spec'];
            } elseif (array_key_exists('box_spec', $frozen)) {
                $comp['box_spec'] = $frozen['box_spec'];
            }
        }
        if (!array_key_exists('shelf_life', $comp)) {
            if (array_key_exists('shelf_life', $payload)) {
                $comp['shelf_life'] = $payload['shelf_life'];
            } elseif (array_key_exists('shelf_life', $frozen)) {
                $comp['shelf_life'] = $frozen['shelf_life'];
            }
        }
        unset($comp['storage_temp']);
        return $comp;
    }

    /**
     * 是否为新 1.0.273 端 payload（带 5+2 新键）。
     * 旧 1.0.272 端只发 compliance 4+SC+包装图 + frozen_attrs(storage_temp/exec_standard)；新端统一发 compliance.storage/exec_standard/box_spec。
     */
    private function isNewCompliancePayload(array $payload): bool
    {
        $comp = (isset($payload['compliance']) && is_array($payload['compliance'])) ? $payload['compliance'] : [];
        foreach (['storage', 'exec_standard', 'box_spec'] as $k) {
            if (array_key_exists($k, $comp) || array_key_exists($k, $payload)) return true;
        }
        return false;
    }

    /** 记录/清除/续期新端标记（Redis；TTL 180 天；缓存丢失仅退化为旧端兼容，不误拦） */
    private function markComplianceClient(int $productId, bool $newClient): void
    {
        try {
            $key = self::COMPLIANCE_CLIENT_KEY_PREFIX . $productId;
            if ($newClient) {
                Cache::set($key, 1, self::COMPLIANCE_CLIENT_TTL);
            } else {
                Cache::delete($key);
            }
        } catch (\Throwable $e) {
            \think\facade\Log::warning('compliance client marker fail pid=' . $productId . ': ' . $e->getMessage());
        }
    }

    private function isNewComplianceClient(int $productId): bool
    {
        try {
            return !empty(Cache::get(self::COMPLIANCE_CLIENT_KEY_PREFIX . $productId));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * P0-2 预包装合规字段落库（小程序端 compliance 子对象；1.0.273 5+2）
     * 外部 key：net_content/shelf_life/origin/producer/storage(→storage_temp)/exec_standard/license_no/packaging_image/import_docs/box_spec/is_import；
     * 兼容旧 key storage_temp（无 storage 时）；is_import 统一转 0/1，避免 "on"/"true"/空串把进口商品误判为非进口。
     */
    private function saveCompliance(int $productId, array $attrs): void
    {
        $row = [];
        $values = [];
        // 先把 legacy storage_temp 归一为 storage（新键 storage 优先）
        if (!array_key_exists('storage', $attrs) && array_key_exists('storage_temp', $attrs)) {
            $attrs['storage'] = $attrs['storage_temp'];
        }
        foreach (self::COMPLIANCE_FIELDS as $key => $maxLength) {
            if (!array_key_exists($key, $attrs)) continue;
            $column = $this->complianceColumn($key);
            if ($key === 'is_import') {
                $values[$column] = ((int)$attrs[$key] === 1) ? 1 : 0;
                continue;
            }
            $value = trim((string)$attrs[$key]);
            if (mb_strlen($value) > $maxLength) throw new ValidateException('合规字段过长：' . $key);
            $values[$column] = $value;
        }
        foreach ($values as $column => $value) {
            $row[$column] = $value;
        }
        if (!$row) return;
        $exists = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        if ($exists) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($row);
        } else {
            $row['product_id'] = $productId;
            Db::name(self::EXT_TABLE)->insert($row);
        }
    }

    /**
     * P0-2 合规缺项（中文名）；严格 3 项（净含量/保质期/贮存条件）+ 进口条件项；
     * legacyFour=true 时旧端净含量/保质期 + 条件项（仅旧 1.0.272 客户端 publish 兼容路径使用）。
     */
    private function missingCompliance(array $ext, bool $legacyFour = false): array
    {
        /** @var \app\common\services\meishida\ProductSchemaService $schema */
        $schema = app()->make(\app\common\services\meishida\ProductSchemaService::class);
        return $schema->missingComplianceFields($schema->complianceValuesFromExt($ext), $legacyFour);
    }

    /** D-462 视频封面上传地址（http(s) 或站内 / 路径；空串清除） */
    private function saveVideoCover(int $productId, string $value): void
    {
        $value = trim($value);
        if ($value !== '') {
            if (mb_strlen($value) > 255) throw new ValidateException('封面地址过长');
            if (!preg_match('#^(https?://|/)#i', $value)) throw new ValidateException('封面地址格式错误');
        }
        $exists = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        if ($exists) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update(['video_cover' => $value]);
        } else {
            Db::name(self::EXT_TABLE)->insert(['product_id' => $productId, 'video_cover' => $value]);
        }
    }

    /** D-464 单品参数：产品优势 / 适合门店 / 推荐做法（各 ≤200 字，空串清除） */
    private function saveProductParams(int $productId, array $params): void
    {
        $map = [
            'advantage' => 'product_advantage',
            'fit_store' => 'fit_store',
            'recommend' => 'recommend_way',
        ];
        $row = [];
        foreach ($map as $key => $column) {
            if (!array_key_exists($key, $params)) continue;
            $value = trim((string)$params[$key]);
            if (mb_strlen($value) > 200) throw new ValidateException('商品参数过长：' . $key);
            $row[$column] = $value;
        }
        if (!$row) return;
        $exists = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        if ($exists) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($row);
        } else {
            $row['product_id'] = $productId;
            Db::name(self::EXT_TABLE)->insert($row);
        }
    }

    /** D-458 商品详情：多行纯文本 -> 段落 HTML；文本未变时保留原 HTML（不丢后台图文） */
    private function contentHtml(array $payload, int $id): string
    {
        $existing = $this->existingContent($id);
        // 未提交 content_text 的更新（其他调用方）不动原详情
        if (!array_key_exists('content_text', $payload)) return $existing ?? '';
        $text = $this->normalizeContentText((string)($payload['content_text'] ?? ''));
        if ($text === '') return '';
        if ($existing !== null && $existing !== '' && $this->contentToText($existing) === $text) {
            return $existing;
        }
        $lines = explode("\n", $text);
        $html = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $html[] = '<p>' . htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }
        return implode('', $html);
    }

    /** 纯文本规范化：统一换行、逐行去首尾空白、丢弃空行，超长报错 */
    private function normalizeContentText(string $text): string
    {
        $text = $this->trimContentLines($text);
        if (mb_strlen($text) > self::CONTENT_MAX) {
            throw new ValidateException('商品详情不能超过 ' . self::CONTENT_MAX . ' 字');
        }
        return $text;
    }

    private function trimContentLines(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line !== '') $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /** 详情 HTML 转回纯文本（段落/换行 -> \n，反转义） */
    private function contentToText(string $html): string
    {
        if ($html === '') return '';
        $text = preg_replace('#<br\s*/?>#i', "\n", $html);
        $text = preg_replace('#</p\s*>#i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $this->trimContentLines($text);
    }

    private function existingContent(int $id): ?string
    {
        if ($id <= 0) return null;
        $row = Db::name('store_product_content')->where('product_id', $id)->where('type', 0)
            ->order('product_id desc')->find();
        return $row ? (string)$row['content'] : null;
    }

    // ==================================================================
    // 2026-12-19 M6 商品文案 5 段：/m6/api/product/save 通道复用入口
    //   M6 的保存服务（V6MerchantProductWriteService）不走本类 createProduct/updateProduct，
    //   而是直接写 store_product + ext；但「详情纯文本 ⇄ 段落 HTML」的转义规则必须与小程序
    //   完全同源，故在此暴露 2 个公开方法供其复用，避免在服务层重写一遍导致两端漂移。
    //   仅新增方法，既有路径（小程序 adminCreate/adminUpdate 等）行为零变化。
    // ==================================================================

    /** 详情当前纯文本（段落 HTML → 多行纯文本；未填 = 空串），与 detail() 的 content_text 同一条规则 */
    public function contentTextOf(int $productId): string
    {
        $html = $this->existingContent($productId);
        return $html === null ? '' : $this->contentToText($html);
    }

    /**
     * 写入商品详情（落库语义与 createProduct/updateProduct 经 ProductRepository 时一致）：
     *  - 规范化：统一换行 / 逐行去首尾空白 / 丢空行，≤2000 字（超长抛 ValidateException）
     *  - 转义：逐行 <p> + htmlspecialchars(ENT_QUOTES|ENT_SUBSTITUTE)，与 contentHtml() 同规则
     *  - 文本未变：保留库里原 HTML（不丢后台图文/富文本）
     *  - 空串：清空详情
     *  - eb_store_product_content 是「每商品 type=0 单行」（全站仅 type=0），故先清后写；同时清 _get_content 缓存
     * @return string 规范化后的纯文本（调用方用于审计快照/回读断言）
     */
    public function saveContentText(int $productId, string $text): string
    {
        if ($productId <= 0) return '';
        $norm = $this->normalizeContentText($text);
        $html = $this->contentHtml(['content_text' => $text], $productId);
        Db::name('store_product_content')->where('product_id', $productId)->where('type', 0)->delete();
        if ($html !== '') {
            Db::name('store_product_content')->insert([
                'product_id' => $productId,
                'content' => $html,
                'type' => 0,
            ]);
        }
        Cache::delete('_get_content' . $productId);
        return $norm;
    }

    /**
     * M1 双轨：与 saveContentText() 完全同一条「规范化 + <p> 转义」规则，但**不落库**，只返回 HTML。
     * 用途：在售商品改详情时，新值要以 HTML 形态进 ext.pending_payload（CONTENT_KEY），
     *       待审核通过再由 ProductMaterialPendingService::apply() 写内容表；
     *       若在这里直接调 saveContentText() 会让未审核内容立刻对外（违反双轨）。
     */
    public function contentHtmlOf(int $productId, string $text): string
    {
        return $this->contentHtml(['content_text' => $text], $productId);
    }

    /**
     * 2026-12-31 老板拍板「小程序改供货价也走待审」：把旧链 payload 里真的变了的供货价摘成待审载荷。
     *
     * 背景：供货价 eb_store_product.cost / eb_store_product_attr_value.cost = 平台分润与商户毛利的
     *       计算基数（ProfitCalcRepository::skuCosts() 结算时实时读这两张表），因此修改必须经平台审核。
     * 口径：商品有对外生效版本时，新值写回参数由调用方落 ext.pending_payload（cost / sku_cost），
     *       本方法把写库 payload 的供货价换回旧值（主表/SKU 保持旧值 → 审核期间仍按旧价结算）；
     *       只有「值真的变了」的规格才进待审（整行回传但值没变不算修改）；
     *       回传值 == 当前待审值（编辑页原样回显）→ 视为未改，不刷新待审时间、不重复提交。
     * 撤销：新端（$pendingAware=true，编辑页输入框回显待审新价）带加载时的待审摘要 $pendingAck，
     *       且与当前待审一致时，把某规格改回「当前生效价」保存 = 撤销该规格的待审供货价（取消键）；
     *       基线不一致（他人已更新/清空待审）→ 不撤销，返回 stale 标记让编辑页刷新。
     * 对齐：按身份（value_id → unique → 规格值组合 setAttrValue 同口径）逐行匹配，无法一一对应 → fail-closed；
     *       缺 cost 键的行回填旧值（不允许 normalize 补 0 绕过审核）；改名/改键时旧键待审迁移或由新键覆盖。
     *
     * @param array  $pendingNow     当前待审区（ProductMaterialPendingService::load 结果）
     * @param bool   $pendingAware   客户端是否感知待审（cost_pending_aware=1）
     * @param string $pendingAck     编辑页加载时看到的待审基线摘要（pendingCostOf.pending_ack）
     * @return array{0:array,1:array,2:string[],3:bool,4:bool,5:int}
     *   [改写后的写库 payload（供货价=旧值）, 待审载荷, 要撤销/迁移的 sku_cost 键, 是否撤商品级 cost, 撤销基线是否已过期, 明确撤销的项数（用户可见）]
     * @throws ValidateException
     */
    private function splitCostForPendingLegacy(array $payload, array $product, int $id, array $pendingNow, bool $pendingAware, string $pendingAck = ''): array
    {
        $svc = \app\common\services\meishida\ProductMaterialPendingService::class;
        $rows = Db::name('store_product_attr_value')->where('product_id', $id)
            ->field('value_id,unique,sku,cost,detail')->order('value_id asc')->select()->toArray();

        // 已有待审供货价：按行（value_id）索引，键与 costImpact/apply 同口径（sku 展示名 → unique → value_id）
        $bySku = $byUnique = [];
        foreach ($rows as $r) {
            $bySku[(string)$r['sku']] = $r;
            $byUnique[(string)$r['unique']] = $r;
        }
        $pendingByVid = [];
        $pendingSkuNow = (isset($pendingNow[$svc::SKU_COST_KEY]) && is_array($pendingNow[$svc::SKU_COST_KEY]))
            ? $pendingNow[$svc::SKU_COST_KEY] : [];
        foreach ($pendingSkuNow as $pk => $pv) {
            if (!is_numeric($pv)) continue;
            $k = (string)$pk;
            $hit = $bySku[$k] ?? ($byUnique[$k] ?? null);
            if ($hit === null) {
                foreach ($rows as $r) {
                    if ((string)$r['value_id'] === $k) { $hit = $r; break; }
                }
            }
            if ($hit) {
                $pendingByVid[(int)$hit['value_id']] = ['key' => $k, 'value' => round((float)$pv, 2)];
            }
        }
        // 撤销/提交基线：编辑页加载时看到的待审摘要；与当前待审不一致（他人已更新/清空/已审核）时，
        // 既不撤销、也不拿旧页面上的数字覆盖或复活待审（stale，回执提示刷新）
        $hasBaseline = $pendingAware && $pendingAck !== '';
        $canCancel = $hasBaseline && hash_equals($svc::ackOf($pendingNow), $pendingAck);
        $staleBaseline = $hasBaseline && !$canCancel;

        $items = [];
        $itemsKey = '';
        if (isset($payload['attrValue']) && is_array($payload['attrValue'])) {
            $items = $payload['attrValue'];
            $itemsKey = 'attrValue';
        } elseif (isset($payload['skus']) && is_array($payload['skus'])) {
            $items = $payload['skus'];
            $itemsKey = 'skus';
        }
        $structureErr = '规格与现有规格无法一一对应（增删或调换规格会改变供货价对应关系），请到电脑端品牌后台「商品编辑」提交平台审核；'
            . '本次请先取消规格增删再保存（售价、库存、资料可直接在小程序保存）';

        // 逐行按身份匹配（不按位置：edit() 会删旧行按 payload 顺序重建，按位置会把别行的旧价写错）
        $matchOf = [];
        if ($items) {
            if (count($items) !== count($rows)) {
                // 增删规格（结构变更）：无法把新规格的供货价逐行对到旧行 → 不能安全双轨，fail-closed
                throw new ValidateException($structureErr);
            }
            $used = [];
            $unmatched = [];
            foreach ($items as $i => $it) {
                if (!is_array($it)) {
                    throw new ValidateException($structureErr);
                }
                $hit = null;
                // ① value_id（PC / 带标识的调用方）
                $vidIn = (int)($it['value_id'] ?? 0);
                if ($vidIn > 0) {
                    foreach ($rows as $r) {
                        if ((int)$r['value_id'] === $vidIn) { $hit = $r; break; }
                    }
                }
                // ② unique
                if ($hit === null) {
                    $uniqIn = is_scalar($it['unique'] ?? null) ? trim((string)$it['unique']) : '';
                    if ($uniqIn !== '' && isset($byUnique[$uniqIn])) $hit = $byUnique[$uniqIn];
                }
                // ③ 规格值组合（setAttrValue 的 unique 真源，与 resolveKeepUnique 同口径）
                if ($hit === null) {
                    $detailIn = [];
                    if (isset($it['detail']) && is_array($it['detail'])) {
                        foreach ($it['detail'] as $dv) {
                            if (is_scalar($dv)) $detailIn[] = (string)$dv;
                        }
                    }
                    $comboIn = implode(',', $detailIn);
                    if ($comboIn !== '') {
                        foreach ($rows as $r) {
                            if (SkuNameService::comboOfRow($r) === $comboIn) { $hit = $r; break; }
                        }
                    } elseif (count($rows) === 1) {
                        // 单规格：只有一行旧数据（detail 为空）→ 直接命中
                        $hit = $rows[0];
                    } else {
                        $skuIn = is_scalar($it['sku'] ?? null) ? trim((string)$it['sku']) : '';
                        if ($skuIn !== '') {
                            foreach ($rows as $r) {
                                if ((string)$r['sku'] === $skuIn) { $hit = $r; break; }
                            }
                        }
                    }
                }
                if ($hit === null || isset($used[(int)$hit['value_id']])) {
                    $unmatched[] = $i;
                    continue;
                }
                $used[(int)$hit['value_id']] = true;
                $matchOf[$i] = $hit;
            }
            // 兜底（旧端改名：detail 随名称变、又不带 value_id）：未匹配行按顺序对到未占用旧行，
            // 仅当「没传 cost 或回传 cost == 该行当前生效价」（= 本次没有改这一行的供货价）才接受；有改价却对不上身份 → fail-closed
            if ($unmatched) {
                // 仅对「完全没有 value_id」的旧端载荷启用兜底；新端带了 value_id 仍对不上 = 规格真的换了 → fail-closed
                $anyVidIn = false;
                foreach ($items as $it0) {
                    if (is_array($it0) && (int)($it0['value_id'] ?? 0) > 0) { $anyVidIn = true; break; }
                }
                if ($anyVidIn) {
                    throw new ValidateException($structureErr);
                }
                $freeRows = [];
                foreach ($rows as $r) {
                    if (!isset($used[(int)$r['value_id']])) $freeRows[] = $r;
                }
                if (count($unmatched) !== count($freeRows)) {
                    throw new ValidateException($structureErr);
                }
                foreach ($unmatched as $ord => $i) {
                    $it = $items[$i];
                    $cand = $freeRows[$ord];
                    $c = (array_key_exists('cost', $it) && is_numeric($it['cost'])) ? round((float)$it['cost'], 2) : null;
                    if ($c !== null && abs($c - round((float)$cand['cost'], 2)) > 0.0001) {
                        throw new ValidateException($structureErr);
                    }
                    // 候选行有待审供货价 → 不猜（避免把被删行的待审价迁移到新规格上）
                    if (isset($pendingByVid[(int)$cand['value_id']])) {
                        throw new ValidateException($structureErr);
                    }
                    // 回写 value_id：setAttrValue 的 resolveKeepUnique 命中旧行 → 保留原 unique
                    // （订单明细 product_sku 存 unique、结算按 unique 挂 SKU 成本；改名若换了 unique，旧未结算订单会回落主表价）
                    $payload[$itemsKey][$i]['value_id'] = (int)$cand['value_id'];
                    $used[(int)$cand['value_id']] = true;
                    $matchOf[$i] = $cand;
                }
            }
        }

        $pendingSku = [];
        $pendingSkuVid = [];
        $cancelKeys = [];
        $dropProductCost = false;
        $cancelStale = false;
        $reverted = 0;
        $rowNo = 0;
        foreach ($matchOf as $i => $row) {
            $rowNo++;
            $it = $items[$i];
            $old = round((float)$row['cost'], 2);
            $vid = (int)$row['value_id'];
            $pend = $pendingByVid[$vid] ?? null;

            // 该行保存后的展示名（与 ProductRepository::setAttrValue 同口径：名称=组合串原样落库，自填名 clean）
            $detailIn = [];
            if (isset($it['detail']) && is_array($it['detail'])) {
                foreach ($it['detail'] as $dv) {
                    if (is_scalar($dv)) $detailIn[] = (string)$dv;
                }
            }
            $combo = implode(',', $detailIn);
            $nameRaw = $it['sku'] ?? '';
            $nameIn = is_scalar($nameRaw) ? trim((string)$nameRaw) : '';
            if ($nameIn === '') {
                $key = ($combo === '' && trim((string)$row['sku']) !== '') ? (string)$row['sku'] : $combo;
            } elseif ($nameIn === $combo) {
                $key = $combo;
            } else {
                $key = SkuNameService::clean($nameIn);
            }
            if ($key === '') {
                // 单规格（仅一行）且库内 sku 为空：保持空键（电脑端单规格待审即用 ""），只有多规格才回落 unique / value_id
                if (count($rows) > 1) {
                    $key = trim((string)$row['unique']);
                    if ($key === '') $key = (string)$vid;
                }
            }

            if (!array_key_exists('cost', $it) || !is_numeric($it['cost'])) {
                // 缺省/非数字供货价：沿用当前生效价（不能经 normalize 补 0 后直接写库绕过审核）
                $payload[$itemsKey][$i]['cost'] = $old;
                continue;
            }
            $new = round((float)$it['cost'], 2);

            if (abs($new - $old) <= 0.0001) {
                // 填回「当前生效价」：
                //   · 感知待审的新端 + 基线一致 → 明确撤销该规格待审；
                //   · 感知待审但基线已变 → 不撤销（stale，回执提示刷新）；
                //   · 旧端/电脑端回传同值 = 没改；若该行改过名 → 旧键待审迁移到新键，避免孤儿键
                if ($pend) {
                    if ($pendingAware) {
                        if ($canCancel) { $cancelKeys[] = $pend['key']; $reverted++; }
                        else { $cancelStale = true; }
                    } elseif ($pend['key'] !== $key) {
                        $cancelKeys[] = $pend['key'];
                        if ($pend['value'] > 0 && abs($pend['value'] - $old) > 0.0001) {
                            $pendingSku[$key] = $pend['value'];
                            $pendingSkuVid[$key] = $vid;
                        }
                    }
                }
                continue;
            }
            if ($pend && $pend['key'] === $key && abs($new - $pend['value']) <= 0.0001) {
                // 回传值 == 当前待审值（编辑页原样回显：只改售价/库存或什么都没改就保存）→ 视为未改供货价：
                // 不重写待审、不刷新待审时间；写库仍用旧值
                $payload[$itemsKey][$i]['cost'] = $old;
                continue;
            }
            if ($staleBaseline) {
                // 编辑页加载的待审基线已过期（他人已把待审改成别的值 / 已撤销 / 已被审核）：本次既不能撤销、
                // 也不能拿旧页面上的数字覆盖或复活待审 → 视为未改（写库回旧值），回执 cost_cancel_stale=1 提示刷新
                $cancelStale = true;
                $payload[$itemsKey][$i]['cost'] = $old;
                continue;
            }
            if ($new <= 0) {
                throw new ValidateException('供货价必须大于 0 元（第 ' . $rowNo . ' 个规格）');
            }
            $pendingSku[$key] = $new;
            $pendingSkuVid[$key] = $vid;
            // 同一规格改过名 / 换了键：旧键待审要被新键覆盖 → 先撤旧键，避免同一行两份待审
            if ($pend && $pend['key'] !== $key) $cancelKeys[] = $pend['key'];
            // 写库回旧值：edit() 会按旧成本重建 SKU 行 → 分润基数在审核通过前保持旧值
            $payload[$itemsKey][$i]['cost'] = $old;
        }

        $oldProduct = round((float)($product['cost'] ?? 0), 2);
        $productPending = null;
        $hasPendingProductCost = isset($pendingNow[$svc::COST_KEY]);
        if (array_key_exists('cost', $payload) && is_numeric($payload['cost'])) {
            $newProduct = round((float)$payload['cost'], 2);
            if (abs($newProduct - $oldProduct) <= 0.0001) {
                if ($pendingAware && $hasPendingProductCost) {
                    if ($canCancel) { $dropProductCost = true; $reverted++; }
                    else { $cancelStale = true; }
                }
            } else {
                if ($newProduct <= 0) {
                    throw new ValidateException('供货价必须大于 0 元');
                }
                if ($hasPendingProductCost && is_numeric($pendingNow[$svc::COST_KEY] ?? null)
                    && abs($newProduct - round((float)$pendingNow[$svc::COST_KEY], 2)) <= 0.0001) {
                    // 商品级回传值 == 当前待审值 → 视为未改
                    $payload['cost'] = $oldProduct;
                } elseif ($staleBaseline) {
                    // 基线已过期：不覆盖 / 不复活商品级待审
                    $cancelStale = true;
                    $payload['cost'] = $oldProduct;
                } else {
                    $productPending = $newProduct;
                    $payload['cost'] = $oldProduct;
                }
            }
        }
        // 规格级有提交/迁移/撤销时：仅当商品级待审 cost 恰等于「当前待审区按全部规格（待审规格取待审值、其余取生效值）派生的最低值」
        // ——即纯派生冗余——才摘除；否则（独立的商品级待审，与规格最低值不一致）保留，不静默丢弃
        if (($pendingSku || $cancelKeys) && $hasPendingProductCost) {
            $pcNow = is_numeric($pendingNow[$svc::COST_KEY] ?? null) ? round((float)$pendingNow[$svc::COST_KEY], 2) : null;
            if ($pcNow === null) {
                $dropProductCost = true;
            } else {
                // 「冗余」= 按当前待审区自身（现有 sku_cost 覆盖到各行后，未涉及规格取生效值）算出的最低值恰好等于该 COST_KEY
                $effByVid = [];
                foreach ($rows as $r) {
                    $effByVid[(int)$r['value_id']] = round((float)$r['cost'], 2);
                }
                foreach ($pendingByVid as $vid0 => $pd0) {
                    $effByVid[$vid0] = $pd0['value'];
                }
                $vals = array_values(array_filter($effByVid, static fn($c) => $c > 0));
                $derived = $vals ? round(min($vals), 2) : null;
                $dropProductCost = ($derived !== null && abs($pcNow - $derived) < 0.0001);
            }
        }

        $pending = $svc::normalizeCostPayload($productPending, $pendingSku);
        $cancelKeys = array_values(array_unique($cancelKeys));
        if (!$pending && !$cancelKeys && !$dropProductCost) {
            return [$payload, [], [], false, $cancelStale, $reverted];
        }
        return [$payload, $pending, $cancelKeys, $dropProductCost, $cancelStale, $reverted];
    }

    /**
     * 2026-12-31：草稿/驳回未上架商品（costReviewRequired=false，改供货价直接写库、不生成待审）也要校验改价权限：
     * 只读判定 payload 里的供货价（商品级 cost / attrValue[].cost）是否与当前生效值不同；不修改 payload。
     */
    private function payloadChangesCost(array $payload, array $product, int $id): bool
    {
        if (array_key_exists('cost', $payload) && is_numeric($payload['cost'])
            && abs(round((float)$payload['cost'], 2) - round((float)($product['cost'] ?? 0), 2)) > 0.0001) {
            return true;
        }
        $items = [];
        if (isset($payload['attrValue']) && is_array($payload['attrValue'])) {
            $items = $payload['attrValue'];
        } elseif (isset($payload['skus']) && is_array($payload['skus'])) {
            $items = $payload['skus'];
        }
        if (!$items) {
            return false;
        }
        $rows = Db::name('store_product_attr_value')->where('product_id', $id)
            ->field('value_id,unique,sku,cost,detail')->order('value_id asc')->select()->toArray();
        $bySku = $byUnique = $byId = [];
        foreach ($rows as $r) {
            $bySku[(string)$r['sku']] = $r;
            $byUnique[(string)$r['unique']] = $r;
            $byId[(int)$r['value_id']] = $r;
        }
        foreach ($items as $it) {
            if (!is_array($it) || !array_key_exists('cost', $it) || !is_numeric($it['cost'])) {
                continue;
            }
            $new = round((float)$it['cost'], 2);
            $hit = null;
            $vidIn = (int)($it['value_id'] ?? 0);
            if ($vidIn > 0 && isset($byId[$vidIn])) $hit = $byId[$vidIn];
            if ($hit === null) {
                $uniqIn = is_scalar($it['unique'] ?? null) ? trim((string)$it['unique']) : '';
                if ($uniqIn !== '' && isset($byUnique[$uniqIn])) $hit = $byUnique[$uniqIn];
            }
            if ($hit === null) {
                $detailIn = [];
                if (isset($it['detail']) && is_array($it['detail'])) {
                    foreach ($it['detail'] as $dv) {
                        if (is_scalar($dv)) $detailIn[] = (string)$dv;
                    }
                }
                $comboIn = implode(',', $detailIn);
                if ($comboIn !== '') {
                    foreach ($rows as $r) {
                        if (SkuNameService::comboOfRow($r) === $comboIn) { $hit = $r; break; }
                    }
                } elseif (count($rows) === 1) {
                    $hit = $rows[0];
                } else {
                    $skuIn = is_scalar($it['sku'] ?? null) ? trim((string)$it['sku']) : '';
                    if ($skuIn !== '' && isset($bySku[$skuIn])) $hit = $bySku[$skuIn];
                }
            }
            if ($hit === null) {
                // 新增规格/对不上身份：带正数供货价 → 视为改供货价（fail-closed 判权）
                if ($new > 0) return true;
                continue;
            }
            if (abs($new - round((float)$hit['cost'], 2)) > 0.0001) {
                return true;
            }
        }
        return false;
    }

    /**
     * M1 双轨：把「资料类」新值从写库 payload 里摘出来放进待审区。
     *
     * @param array  $payload   原始请求体（新值）
     * @param array  $paramsNew normalizeProductParams($payload) 的结果（新值已归一化，用于取规范值）
     * @param array  $product   编辑前主表快照（旧值）
     * @param int    $id
     * @return array [待审字段集, 写库 payload（资料字段已替换成旧值）]
     */
    private function m1SplitPendingMaterial(array $payload, array $paramsNew, array $product, int $id): array
    {
        $Svc = \app\common\services\meishida\ProductMaterialPendingService::class;
        $pending = [];
        $write = $payload;

        // 1) 主表标量/文本/图片（写库用旧值 → edit() 写成 no-op）
        foreach (['store_name' => 'store_name', 'store_info' => 'store_info', 'keyword' => 'keyword',
                     'unit_name' => 'unit_name', 'video_link' => 'video_link'] as $key => $col) {
            if (!array_key_exists($key, $payload)) continue;
            $pending[$col] = (string)($paramsNew[$col] ?? '');
            $write[$key] = (string)($product[$col] ?? '');
        }
        // 主图 / 图集：2026-12-20 13:35 免审口径 —— **不摘到待审区**，保留在 $write 里由 edit() 直接落主表，
        // 后面的 safeSync 会把 image 回刷到 eb_store_spu（C 端列表即时可见）。
        // 即使同一批里还有名称/文案等字段要进待审区，图片也是即时生效的（两者互不影响）。
        if (array_key_exists('cate_id', $payload)) {
            $pending['cate_id'] = (int)($paramsNew['cate_id'] ?? 0);
            $write['cate_id'] = (int)($product['cate_id'] ?? 0);
        }
        if (array_key_exists('cate_code', $payload) || array_key_exists('cate_l1_code', $payload) || array_key_exists('cate_l2_code', $payload)) {
            $code = $this->normalizeCateCode($payload);
            if ($code !== null) $pending['cate_code'] = $code;
            $write['cate_code'] = (string)($product['cate_code'] ?? '');
            unset($write['cate_l1_code'], $write['cate_l2_code']);
        }

        // 2) 详情富文本：新 HTML 进待审区；写库用旧 HTML（edit 由 $data['content'] 覆盖）
        if (array_key_exists('content_text', $payload)) {
            $pending[$Svc::CONTENT_KEY] = (string)($paramsNew['content'] ?? '');
            $write['content_text'] = $this->contentToText((string)$this->existingContent($id));
        }

        // 3) 冻品资质属性（ext 列同名）
        if (isset($payload['frozen_attrs']) && is_array($payload['frozen_attrs'])) {
            foreach (self::FROZEN_FIELDS as $key => $_max) {
                if (!array_key_exists($key, $payload['frozen_attrs'])) continue;
                $pending[$key] = (string)$payload['frozen_attrs'][$key];
            }
            unset($write['frozen_attrs']);
        }

        // 4) 预包装合规（外部 key → ext 列）
        if (isset($payload['compliance']) && is_array($payload['compliance'])) {
            $comp = $payload['compliance'];
            if (!array_key_exists('storage', $comp) && array_key_exists('storage_temp', $comp)) {
                $comp['storage'] = $comp['storage_temp'];
            }
            foreach (self::COMPLIANCE_FIELDS as $key => $_max) {
                if (!array_key_exists($key, $comp) && !array_key_exists($key, $payload)) continue;
                $raw = array_key_exists($key, $comp) ? $comp[$key] : $payload[$key];
                $column = self::COMPLIANCE_COLUMN_MAP[$key] ?? $key;
                $pending[$column] = $key === 'is_import' ? ((int)$raw === 1 ? 1 : 0) : (string)$raw;
            }
            unset($write['compliance']);
        }

        // 5) 视频封面 / 商品参数（ext 列）
        if (array_key_exists('video_cover', $payload)) {
            $pending['video_cover'] = (string)$payload['video_cover'];
            unset($write['video_cover']);
        }
        if (isset($payload['product_params']) && is_array($payload['product_params'])) {
            $map = ['advantage' => 'product_advantage', 'fit_store' => 'fit_store', 'recommend' => 'recommend_way'];
            foreach ($map as $key => $column) {
                if (!array_key_exists($key, $payload['product_params'])) continue;
                $pending[$column] = (string)$payload['product_params'][$key];
            }
            unset($write['product_params']);
        }
        if (array_key_exists('custom_specs', $payload)) {
            $pending['custom_specs'] = is_array($payload['custom_specs'])
                ? json_encode($payload['custom_specs'], JSON_UNESCAPED_UNICODE)
                : (string)$payload['custom_specs'];
            unset($write['custom_specs']);
        }

        return [$Svc::pick($pending), $write];
    }

    // ==================================================================
    // P1b-2a 平台代录 / 完整编辑（admin 身份，2026-12-15）
    // 设计：
    //  - 复用小程序正路：normalizeProductParams + ProductRepository::checkParams/create/edit
    //    + 本类既有私有 helpers（saveTiers/saveFrozen/saveCompliance/saveVideoCover/
    //      saveProductParams/saveAuditStatus/contentHtml/missingCompliance）；
    //  - 不改商户端 createProduct/updateProduct 路径；
    //  - 补齐：meishida_product_attr_value（类目属性）、ext.box_spec、store_product.bar_code
    //    /min_price/cost、store_product_attr_value.min_price、质量分重算；
    //  - 审核/上架/状态/归属等由服务端决定；平台编辑不触发复审、不自动下架；
    //  - 本方法只做 DB 写入（含 SPU/缓存/质量分）；sima_log / msd_operation_log / 通知
    //    由 ProductAgentService 在返回后写（失败不阻断主流程）。
    // ==================================================================

    /**
     * 1.0.274 销售单位（P1）：
     * - ADMIN_UNIT_OPTIONS 为常用单位（管理端下拉/文档展示；保留旧 6 项并补齐小程序自定义规格可自动取到的单位）；
     * - 校验不再限枚举：按 ADMIN_UNIT_PATTERN + 1–8 字安全规则（与小程序自定义规格同口径），
     *   允许中文/字母/数字及 . / - ×（kg、ml、g、L、斤、枚、提、桶…均可）；禁空格/HTML/<>/控制字符/emoji；
     * - 与 CRMEB StoreProductValidate::unit_name max:8 对齐（DB unit_name varchar(16)）。
     */
    const ADMIN_UNIT_OPTIONS = ['件', '箱', '组', '袋', '包', '条', '盒', '个', '枚', '提', '把', '瓶', '桶', '听', '罐', '斤', 'kg', 'ml', 'g', 'L', '升'];
    const ADMIN_UNIT_MAX_LEN = 8;
    const ADMIN_UNIT_PATTERN = '/^[\x{4e00}-\x{9fa5}A-Za-z0-9.\/\-×]+$/u';
    const ADMIN_DELIVERY_WAYS = [1, 2, 3];
    const ADMIN_SKU_MAX = 50;
    const ADMIN_TIER_MIN_DISCOUNT = 0.15;
    const ADMIN_PRICE_MAX = 999999.99;
    const ADMIN_STOCK_MAX = 99999999;
    const ADMIN_CUSTOMER_TYPE_TEXT = [
        'wholesale' => '二批',
        'chain' => '餐饮连锁',
        'restaurant' => '餐饮门店',
        'canteen' => '政企校食堂',
    ];
    const ADMIN_COMPLIANCE_NAMES = [
        'net_content' => '净含量',
        'shelf_life' => '保质期',
        'storage' => '储存温度（贮存条件）',
        'origin' => '产地',
        'producer' => '生产商',
        'license_no' => '生产许可证号(SC)',
        'exec_standard' => '执行标准 / 产品标准号',
        'standard_no' => '执行标准 / 产品标准号',
        'packaging_image' => '包装图',
        'import_docs' => '报关单/检疫证明',
        'box_spec' => '箱规',
    ];
    const ADMIN_FROZEN_NAMES = [
        'variety' => '品种',
        'brand_name' => '品牌',
        'standard_no' => '执行标准 / 产品标准号',
        'shelf_life' => '保质期',
        'storage_temp' => '储存温度（贮存条件）',
        'exec_standard' => '执行标准 / 产品标准号',
        'glaze_rate' => '包冰率',
        'box_spec' => '箱规',
    ];

    /**
     * 1.0.274 销售单位安全校验（与小程序自定义规格同口径）：
     * trim 后非空、1–8 字、仅中文/字母/数字及 . / - × 且至少含 1 个中文/字母/数字；
     * 空格、<>、HTML 实体、控制字符、emoji、全角符号等一律拒绝。
     */
    public static function isValidUnitName(string $unit): bool
    {
        $unit = trim($unit);
        if ($unit === '' || mb_strlen($unit) > self::ADMIN_UNIT_MAX_LEN) {
            return false;
        }
        if (!preg_match(self::ADMIN_UNIT_PATTERN, $unit)) {
            return false;
        }
        return (bool)preg_match('/[\x{4e00}-\x{9fa5}A-Za-z0-9]/u', $unit);
    }

    /**
     * 平台代录新建（P1b-2a）。
     * @param int    $adminId      管理员 ID（仅用于返回 agent；日志由 service 写）
     * @param string $adminAccount 管理员账号（审计；日志由 service 写）
     * @param int    $merId        归属商户（必须启用且未删除）
     * @param array  $payload      原始请求体 {product, attr, attrValue, tiers}
     * @param int    $submit       0=保存草稿 1=提交审核
     * @param array  $opts         ['force_price'=>bool,'force_tier'=>bool,'auto_approve'=>bool]
     * @return array
     */
    public function adminCreate(int $adminId, string $adminAccount, int $merId, array $payload, int $submit, array $opts = []): array
    {
        $submit = $submit === 1 ? 1 : 0;
        $forcePrice = !empty($opts['force_price']);
        $forceTier = !empty($opts['force_tier']);
        $autoApprove = !empty($opts['auto_approve']);
        $now = date('Y-m-d H:i:s');
        $auditRequired = \app\common\services\meishida\ProductAuditConfig::required();
        $merchant = $this->adminAssertMerchant($merId);

        $parts = $this->adminPayloadParts($payload);
        $eff = $this->adminBuildEffective($parts, [], 'full', [
            'force_price' => $forcePrice,
            'force_tier' => $forceTier,
        ], $submit, true, $now);
        if ($eff['errors']) {
            throw new \app\common\services\meishida\ProductAgentException($this->adminErrorHeadline($eff['errors']), $eff['errors']);
        }

        $productRepo = app()->make(ProductRepository::class);
        $params = $this->normalizeProductParams($eff['normalized'], $merId, 0);
        $data = $productRepo->checkParams($params, $merId);
        // 服务端强制字段：忽略客户端传入的审核/上架/状态
        $data['is_show'] = 0;
        $data['status'] = 1;
        $data['mer_status'] = 1;
        $data['type'] = 0;
        $data['is_del'] = 0;

          // 2026-12-16：负毛利（售价/档位<成本）即使免审核开关关闭/auto_approve，也必须进入平台人工审核
          $negProfit = $this->adminEffectiveNegative($eff);
          $autoApproved = ($submit === 1) && ($autoApprove || !$auditRequired) && !$negProfit;
        $auditStatus = $submit === 1
            ? ($autoApproved ? self::AUDIT_APPROVED : self::AUDIT_PENDING)
            : self::AUDIT_DRAFT;

        $pid = 0;
        Db::transaction(function () use (&$pid, $productRepo, $data, $eff, $submit, $autoApproved, $auditStatus, $auditRequired, $autoApprove, $now) {
            $pid = (int)$productRepo->create($data, 0);
            if ($pid <= 0) {
                throw new ValidateException('商品创建失败');
            }
            $this->adminAfterProductWrite($pid, $eff, $submit, $autoApproved, $auditStatus, $auditRequired, $autoApprove, $now);
        });

        // 事务后：SPU 同步 + 清缓存（失败只记日志，不回滚已落库商品）
        $this->adminSyncSpuAndCache($pid);
        // 2026-12-20 补丁（spu-newpath-fix）：平台代录新建后按主表整行回刷 SPU（幂等兜底）
        app()->make(SpuSyncService::class)->safeSync($pid, $merId);

        $isShow = (int)Db::name('store_product')->where('product_id', $pid)->value('is_show');
        $finalStatus = $this->adminCurrentAuditStatus($pid);
        if ($finalStatus === null) {
            $finalStatus = $auditStatus;
        }

        return [
            'product_id' => $pid,
            'mer_id' => $merId,
            'mer_name' => (string)($merchant['mer_name'] ?? ''),
            'store_name' => (string)$eff['product']['store_name'],
            'product_name' => (string)$eff['product']['store_name'],
            'audit_status' => $finalStatus,
            'is_show' => $isShow,
            'submitted' => $submit === 1,
            'auto_approved' => $autoApproved,
              'auto_approve_forced' => $autoApprove,
              'negative_profit' => $negProfit,
              'audit_enabled' => $auditRequired,
            'warnings' => $eff['warnings'],
            'changed_fields' => $eff['changed_fields'],
            'diff' => [],
            'diff_fields' => [],
            'mode' => 'full',
            'before_audit_status' => null,
            'before_is_show' => 0,
            'now' => $now,
            'admin_id' => $adminId,
        ];
    }

    /**
     * 平台编辑（full / restricted，P1b-2a）。
     * - 不触发复审、不自动下架；保持当前 audit_status/is_show（submit=1 除外）；
     * - restricted：mer_id/cate_id/cate_code/spec_type/规格组/SKU 集合不可变；
     * - submit=1：仅 audit_status ∈ {0,2}（草稿/已驳回）可提交；待审/已通过报错；
     * - 禁止修改归属商户。
     * @return array
     */
    public function adminUpdate(int $adminId, string $adminAccount, int $productId, array $payload, int $submit, string $mode = 'full', array $opts = []): array
    {
        $submit = $submit === 1 ? 1 : 0;
        $mode = $mode === 'restricted' ? 'restricted' : 'full';
        $forcePrice = !empty($opts['force_price']);
        $forceTier = !empty($opts['force_tier']);
        $autoApprove = !empty($opts['auto_approve']);
        $now = date('Y-m-d H:i:s');
        $auditRequired = \app\common\services\meishida\ProductAuditConfig::required();

        $state = $this->adminLoadState($productId);
        $curP = $state['product'];
        $curExt = $state['ext'];
        $merId = (int)($curP['mer_id'] ?? 0);
        $merchant = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_name,status,mer_state,is_del')->find() ?: [];

        // 禁止改归属商户（编辑时 mer_id 不可变）
        if (array_key_exists('mer_id', $payload) && $payload['mer_id'] !== null && $payload['mer_id'] !== ''
            && (int)$payload['mer_id'] > 0 && (int)$payload['mer_id'] !== $merId) {
            throw new ValidateException('不支持修改商品归属品牌');
        }

        // 提交状态门槛（先于字段校验，给出明确状态原因）：仅草稿(0)/已驳回(2) 可提交；无 ext 视为草稿
        $beforeStatus = $curExt ? (int)($curExt['audit_status'] ?? 0) : self::AUDIT_DRAFT;
        if ($submit === 1) {
            if ($beforeStatus === self::AUDIT_PENDING) {
                throw new ValidateException('商品已在审核中');
            }
            if ($beforeStatus === self::AUDIT_APPROVED) {
                throw new ValidateException('商品已通过审核，无需提交；平台编辑保存后即时生效');
            }
            if (!in_array($beforeStatus, [self::AUDIT_DRAFT, self::AUDIT_REJECTED], true)) {
                throw new ValidateException('当前商品状态不支持提交审核');
            }
        }
        $beforeIsShow = (int)($curP['is_show'] ?? 0);

        $parts = $this->adminPayloadParts($payload);
        $eff = $this->adminBuildEffective($parts, $state, $mode, [
            'force_price' => $forcePrice,
            'force_tier' => $forceTier,
        ], $submit, false, $now);
        if ($eff['errors']) {
            throw new \app\common\services\meishida\ProductAgentException($this->adminErrorHeadline($eff['errors']), $eff['errors']);
        }
          $negProfit = $this->adminEffectiveNegative($eff);
          $autoApproved = ($submit === 1) && ($autoApprove || !$auditRequired) && !$negProfit;
        $auditStatus = $submit === 1
            ? ($autoApproved ? self::AUDIT_APPROVED : self::AUDIT_PENDING)
            : $beforeStatus;

        $productRepo = app()->make(ProductRepository::class);
        $params = $this->normalizeProductParams($eff['normalized'], $merId, $productId);
        $data = $productRepo->checkParams($params, $merId, $productId);
        // 服务端强制：编辑保持当前上下架（submit 时由 adminApplyAuditState 切换）；type 固定 0
        $data['is_show'] = $beforeIsShow;
        $data['status'] = 1;
        $data['mer_status'] = 1;
        $data['type'] = 0;

        Db::transaction(function () use ($productId, $productRepo, $data, $merId, $eff, $submit, $autoApproved, $auditStatus, $auditRequired, $autoApprove, $now) {
            $productRepo->edit($productId, $data, $merId, 0);
            $this->adminAfterProductWrite($productId, $eff, $submit, $autoApproved, $auditStatus, $auditRequired, $autoApprove, $now);
        });

        $this->adminSyncSpuAndCache($productId);
        // 2026-12-20 补丁（spu-newpath-fix）：平台 POST /sys/meishida/product/manage/update 保存后回刷。
        // adminSyncSpuAndCache() 只做 changeStatus（仅 status），不含价格/划线价/名称镜像；
        // edit() 修根后这里再整行回刷一次，保证平台改价后列表=详情。
        app()->make(SpuSyncService::class)->safeSync($productId, $merId);

        $isShow = (int)Db::name('store_product')->where('product_id', $productId)->value('is_show');
        $finalStatus = $this->adminCurrentAuditStatus($productId);
        if ($finalStatus === null) {
            $finalStatus = $auditStatus;
        }

        return [
            'product_id' => $productId,
            'mer_id' => $merId,
            'mer_name' => (string)($merchant['mer_name'] ?? ''),
            'store_name' => (string)$eff['product']['store_name'],
            'product_name' => (string)$eff['product']['store_name'],
            'audit_status' => $finalStatus,
            'is_show' => $isShow,
            'submitted' => $submit === 1,
            'auto_approved' => $autoApproved,
              'auto_approve_forced' => $autoApprove,
              'negative_profit' => $negProfit,
            'audit_enabled' => $auditRequired,
            'warnings' => $eff['warnings'],
            'changed_fields' => $eff['changed_fields'],
            'diff' => $eff['diff'],
            'diff_fields' => $eff['diff_fields'],
            'mode' => $mode,
            'before_audit_status' => $beforeStatus,
            'before_is_show' => $beforeIsShow,
            'now' => $now,
            'admin_id' => $adminId,
        ];
    }

    // ------------------------------------------------------------------
    // admin 入口内部 helpers
    // ------------------------------------------------------------------

    /** 代录商户必须启用且未删除 */
    private function adminAssertMerchant(int $merId): array
    {
        if ($merId <= 0) {
            throw new ValidateException('请选择有效的归属品牌（仅启用且未删除品牌）');
        }
        $m = Db::name('merchant')->where('mer_id', $merId)
            ->field('mer_id,mer_name,status,mer_state,is_del')->find();
        if (!$m || (int)$m['is_del'] === 1 || (int)$m['status'] !== 1 || (int)$m['mer_state'] !== 1) {
            throw new ValidateException('请选择有效的归属品牌（仅启用且未删除品牌）');
        }
        return $m;
    }

    /** 拆分请求体：未传的 attr/attrValue/tiers 用 null 表示「继承/不修改」 */
    private function adminPayloadParts(array $payload): array
    {
        return [
            'product' => (isset($payload['product']) && is_array($payload['product'])) ? $payload['product'] : [],
            'attr' => (array_key_exists('attr', $payload) && is_array($payload['attr'])) ? $payload['attr'] : null,
            'attrValue' => (array_key_exists('attrValue', $payload) && is_array($payload['attrValue'])) ? $payload['attrValue'] : null,
            'tiers' => (array_key_exists('tiers', $payload) && is_array($payload['tiers'])) ? array_values($payload['tiers']) : null,
        ];
    }

    /** 读取商品当前完整状态（更新用） */
    private function adminLoadState(int $productId): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$product) {
            throw new ValidateException('商品不存在');
        }
        $ext = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find() ?: [];

        $attrRows = Db::name('store_product_attr')->where('product_id', $productId)
            ->order('type asc')->select()->toArray();
        $attr = [];
        foreach ($attrRows as $row) {
            $detail = [];
            foreach (explode('-!-', (string)$row['attr_values']) as $v) {
                $v = trim($v);
                if ($v !== '') {
                    $detail[] = ['value' => $v];
                }
            }
            $attr[] = ['value' => (string)$row['attr_name'], 'detail' => $detail];
        }

        $skuRows = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->order('value_id asc')
            ->field('value_id,sku,`unique`,detail,price,cost,ot_price,stock,bar_code,image,weight,volume,is_default_select,is_show,min_price')
            ->select()->toArray();
        $skus = [];
        foreach ($skuRows as $s) {
            $detail = $this->adminNormalizeSkuDetail($s['detail'] ?? ($s['sku'] ?? ''));
            if ((int)($product['spec_type'] ?? 0) === 0) {
                $detail = [];
            }
            $skus[] = [
                'value_id' => (int)$s['value_id'],
                'sku' => (string)$s['sku'],
                'unique' => (string)$s['unique'],
                'detail' => $detail,
                'price' => (float)$s['price'],
                'cost' => (float)$s['cost'],
                'ot_price' => (float)$s['ot_price'],
                'stock' => (int)$s['stock'],
                'bar_code' => (string)$s['bar_code'],
                'image' => (string)$s['image'],
                'weight' => (float)$s['weight'],
                'volume' => (float)$s['volume'],
                'is_default_select' => (int)$s['is_default_select'],
                'is_show' => (int)$s['is_show'],
                'min_price' => (float)$s['min_price'],
            ];
        }

        // 2026-12-23 取消多档位价：不再读取档位表，编辑页按各规格售价回显
        $tiers = [];

        $attrs = [];
        $attrValRows = Db::name('meishida_product_attr_value')->alias('v')
            ->leftJoin('meishida_attr_def d', 'd.attr_id = v.attr_id')
            ->where('v.product_id', $productId)
            ->field('d.attr_key,v.value_text,v.value_num')
            ->select()->toArray();
        foreach ($attrValRows as $r) {
            $k = (string)($r['attr_key'] ?? '');
            if ($k === '') {
                continue;
            }
            if ($r['value_text'] !== null && trim((string)$r['value_text']) !== '') {
                $attrs[$k] = (string)$r['value_text'];
            } elseif ($r['value_num'] !== null) {
                $attrs[$k] = (string)$r['value_num'];
            } else {
                $attrs[$k] = '';
            }
        }

        return [
            'product' => $product,
            'ext' => $ext,
            'attr' => $attr,
            'specs' => $attrRows,
            'skus' => $skus,
            'tiers' => $tiers,
            'attrs' => $attrs,
            'content' => $this->existingContent($productId) ?? '',
        ];
    }

    /**
     * 计算生效数据 + 草稿/提交校验 + warnings + diff。
     * @param array  $parts    {product, attr|null, attrValue|null, tiers|null}
     * @param array  $state    adminLoadState()（create 时为空）
     * @param string $mode     full|restricted
     * @param array  $opts     force_price / force_tier
     * @param int    $submit   0|1
     * @param bool   $isCreate
     * @param string $now
     * @return array
     */
    private function adminBuildEffective(array $parts, array $state, string $mode, array $opts, int $submit, bool $isCreate, string $now): array
    {
        $errors = [];
        $warnings = [];
        $forcePrice = !empty($opts['force_price']);
        $forceTier = !empty($opts['force_tier']);
        $isUpdate = !$isCreate;
        $p = (isset($parts['product']) && is_array($parts['product'])) ? $parts['product'] : [];
        $curP = $isUpdate ? ($state['product'] ?? []) : [];
        $curExt = $isUpdate ? ($state['ext'] ?? []) : [];

        // 取值：入参优先 → 编辑继承库值 → 默认
        $ps = function (string $key, string $default = '') use ($p, $curP, $isUpdate): string {
            if (array_key_exists($key, $p)) {
                $v = $p[$key];
                return is_scalar($v) ? trim((string)$v) : $default;
            }
            if ($isUpdate && array_key_exists($key, $curP)) {
                $v = $curP[$key];
                return $v === null ? $default : trim((string)$v);
            }
            return $default;
        };
        $pi = function (string $key, int $default = 0) use ($p, $curP, $isUpdate): int {
            if (array_key_exists($key, $p)) {
                $v = $p[$key];
                return is_scalar($v) ? (int)$v : $default;
            }
            if ($isUpdate && array_key_exists($key, $curP) && $curP[$key] !== null) {
                return (int)$curP[$key];
            }
            return $default;
        };
        $pv = function (string $key, $default = null) use ($p, $curP, $isUpdate) {
            if (array_key_exists($key, $p)) {
                return $p[$key];
            }
            if ($isUpdate && array_key_exists($key, $curP)) {
                return $curP[$key];
            }
            return $default;
        };

        // ---------------- 1. 基础信息 ----------------
        // 长度：新建/改动值按表单上限（60/120/60）；编辑时「未改动的存量值」放宽到 DB 列上限
        // （现网 618–622 的 store_info=127 字，若严格按 120 会无法保存/编辑历史商品）
        $oldStoreName = $isUpdate ? trim((string)($curP['store_name'] ?? '')) : '';
        $oldStoreInfo = $isUpdate ? trim((string)($curP['store_info'] ?? '')) : '';
        $oldKeyword = $isUpdate ? trim((string)($curP['keyword'] ?? '')) : '';
        $storeName = $ps('store_name');
        if ($storeName === '') {
            $errors['store_name'] = '请填写商品名称';
        } elseif (mb_strlen($storeName) > (($isUpdate && $storeName === $oldStoreName) ? 128 : 60)) {
            $errors['store_name'] = '商品名称不能超过 60 个字';
        }
        $storeInfo = $ps('store_info');
        if (mb_strlen($storeInfo) > (($isUpdate && $storeInfo === $oldStoreInfo) ? 256 : 120)) {
            $errors['store_info'] = '卖点/简介不能超过 120 个字';
        }
        $keyword = $ps('keyword');
        if (mb_strlen($keyword) > (($isUpdate && $keyword === $oldKeyword) ? 128 : 60)) {
            $errors['keyword'] = '关键词不能超过 60 个字';
        }
        $unitName = $ps('unit_name', '件');
        if ($unitName === '') {
            $unitName = '件';
        }
        if (!self::isValidUnitName($unitName)) {
            $errors['unit_name'] = '销售单位支持常用单位或自定义（1–8 字，不能含空格、HTML 或特殊符号）';
        }
        // 2026-12-23 B1：SKU 级售卖单位 / 包装规格的「商品级兜底值」
        //   商品级 unit_name 就是上面 $unitName；商品级 box_spec = 本次提交的顶层/compliance.box_spec，
        //   没提交则沿用库里 ext.box_spec（编辑时不清空）。
        $compInRaw = is_array($p['compliance'] ?? null) ? $p['compliance'] : [];
        $boxSpecFallback = trim((string)($p['box_spec'] ?? ($compInRaw['box_spec'] ?? '')));
        if ($boxSpecFallback === '' && is_array($p['frozen_attrs'] ?? null)) {
            $boxSpecFallback = trim((string)($p['frozen_attrs']['box_spec'] ?? ''));
        }
        if ($boxSpecFallback === '') {
            $boxSpecFallback = SkuUnitService::clean((string)($curExt['box_spec'] ?? ''), SkuUnitService::BOX_SPEC_MAX);
        }
        // 规格级两列只有 DDL 上过才写（未上时读侧回退商品级，接口不会 500）
        $skuUnitColsReady = SkuUnitService::available();

        // ---------------- 2. 分类双轨（旧 cate_id + v3 cate_code） ----------------
        $cateId = $pi('cate_id', 0);
        $cateCode = $ps('cate_code', '');
        if ($cateId <= 0 && $cateCode !== '') {
            $sug = \app\common\services\meishida\ProductAgentService::cateMap();
            if (isset($sug[$cateCode])) {
                $cateId = (int)$sug[$cateCode];
            }
        }
        $cateRow = $cateId > 0 ? \app\common\services\meishida\ProductAgentService::platformCategoryRow($cateId) : null;
        if ($cateId > 0 && !$cateRow) {
            $errors['cate_id'] = '平台分类不存在或不可用';
        }
        if ($cateId <= 0) {
            $errors['cate_id'] = ($cateCode !== '' && $submit === 1)
                ? '该 v3 分类暂无旧分类映射，请选择平台旧分类'
                : '请选择平台旧分类';
        }
        if ($cateCode === '' && $cateId > 0 && $cateRow) {
            $derived = \app\common\services\meishida\ProductAgentService::v3CodesForOldCate($cateId);
            if (count($derived) === 1) {
                $cateCode = (string)$derived[0];
            }
        }
        if ($cateCode !== '') {
            if (!preg_match('/^\d{4}$/', $cateCode)) {
                $errors['cate_code'] = '商品分类编码格式错误（应为 4 位数字，如 1101）';
            } else {
                $v3 = \app\common\services\meishida\ProductAgentService::cateDefRow($cateCode);
                if (!$v3) {
                    $errors['cate_code'] = '商品分类不存在，请重新选择分类';
                } elseif ((int)($v3['status'] ?? 1) !== 1) {
                    $errors['cate_code'] = '该商品分类已停用，请重新选择分类';
                }
            }
        } elseif ($submit === 1 && !isset($errors['cate_code'])) {
            $errors['cate_code'] = '请选择商品分类（v3 二级分类）';
        }

        // ---------------- 3. 规格组 & SKU ----------------
        $specType = $pi('spec_type', 0);
        if (!in_array($specType, [0, 1], true)) {
            $errors['spec_type'] = '规格类型错误';
            $specType = 0;
        }

        if (is_array($parts['attr'])) {
            $attrRaw = $parts['attr'];
        } elseif ($isUpdate) {
            $attrRaw = $state['attr'] ?? [];
        } else {
            $attrRaw = [];
        }
        $attrGroups = [];
        $attrErr = [];
        if ($specType === 1) {
            $attrGroups = $this->adminNormalizeAttrGroups($attrRaw);
            if (!$attrGroups) {
                $errors['attr'] = '多规格商品请填写规格组（至少 1 组 1 个规格值）';
            } else {
                $seenNames = [];
                foreach ($attrGroups as $g) {
                    $gname = (string)$g['value'];
                    if ($gname === '') {
                        $attrErr[] = '规格名不能为空';
                        continue;
                    }
                    if (mb_strlen($gname) > 30) {
                        $attrErr[] = '规格长度不能超过30个字符';
                    }
                    if (isset($seenNames[$gname])) {
                        $attrErr[] = '规格重复';
                    }
                    $seenNames[$gname] = true;
                    if (empty($g['detail'])) {
                        $attrErr[] = '规格组「' . $gname . '」至少需要 1 个规格值';
                        continue;
                    }
                    $seenVals = [];
                    foreach ($g['detail'] as $d) {
                        $dv = (string)$d['value'];
                        if ($dv === '') {
                            $attrErr[] = '规格值不能为空';
                        }
                        if (mb_strlen($dv) > 30) {
                            $attrErr[] = '规格值长度不能超过30个字符';
                        }
                        if ($dv !== '' && isset($seenVals[$dv])) {
                            $attrErr[] = '属性重复';
                        }
                        $seenVals[$dv] = true;
                    }
                }
                if ($attrErr) {
                    $errors['attr'] = implode('；', array_values(array_unique($attrErr)));
                }
            }
        } else {
            $attrGroups = [];
        }

        if (is_array($parts['attrValue'])) {
            $skuRaw = $parts['attrValue'];
        } elseif ($isUpdate) {
            $skuRaw = $state['skus'] ?? [];
        } else {
            $skuRaw = [];
        }
        $skus = [];
        $skuErr = [];
        $seenSku = [];
        foreach (array_values($skuRaw) as $si => $row) {
            $row = is_array($row) ? $row : [];
            $detail = $this->adminNormalizeSkuDetail($row['detail'] ?? ($row['sku'] ?? ''));
            if ($specType === 0) {
                $detail = [];
            } else {
                if (count($detail) !== count($attrGroups)) {
                    $skuErr[] = 'SKU ' . ($si + 1) . ' 的规格值数量与规格组不一致';
                } else {
                    foreach ($detail as $di => $dv) {
                        $allowed = [];
                        foreach (($attrGroups[$di]['detail'] ?? []) as $ad) {
                            $allowed[] = (string)$ad['value'];
                        }
                        if (!in_array($dv, $allowed, true)) {
                            $skuErr[] = 'SKU ' . ($si + 1) . ' 规格值「' . $dv . '」不在规格组「' . ($attrGroups[$di]['value'] ?? '') . '」中';
                        }
                    }
                }
            }
            $skuStr = $specType === 1 ? implode(',', $detail) : '';
            if (isset($seenSku[$skuStr])) {
                $skuErr[] = '商品SKU重复';
            }
            $seenSku[$skuStr] = true;

            $price = round((float)($row['price'] ?? 0), 2);
            $cost = round((float)($row['cost'] ?? 0), 2);
            $otPrice = round((float)($row['ot_price'] ?? 0), 2);
            $stock = (int)($row['stock'] ?? 0);
            $barCode = trim((string)($row['bar_code'] ?? ''));
            $image = trim((string)($row['image'] ?? ''));
            $weight = round((float)($row['weight'] ?? 0), 2);
            $volume = round((float)($row['volume'] ?? 0), 2);
            $isDefault = (int)($row['is_default_select'] ?? 0) === 1 ? 1 : 0;
            $isShow = array_key_exists('is_show', $row) ? ((int)$row['is_show'] === 1 ? 1 : 0) : 1;
            // 2026-12-23 B1：每个规格自己的售卖单位 / 包装规格（2026-12-24：本次提交的 attrValue 行必填；
            // 未提交 attrValue、继承库中旧 SKU 的局部更新仍走下面的兜底，不扫存量、不报错）
            $skuUnit = SkuUnitService::clean($row['unit'] ?? '', SkuUnitService::UNIT_MAX);
            $skuBoxSpec = SkuUnitService::clean($row['box_spec'] ?? '', SkuUnitService::BOX_SPEC_MAX);
            if (array_key_exists('unit', $row) && SkuUnitService::tooLong($row['unit'], SkuUnitService::UNIT_MAX)) {
                $skuErr[] = 'SKU ' . ($si + 1) . ' 售卖单位不能超过 ' . SkuUnitService::UNIT_MAX . ' 个字';
            }
            if (array_key_exists('box_spec', $row) && SkuUnitService::tooLong($row['box_spec'], SkuUnitService::BOX_SPEC_MAX)) {
                $skuErr[] = 'SKU ' . ($si + 1) . ' 包装规格不能超过 ' . SkuUnitService::BOX_SPEC_MAX . ' 个字';
            }
            // 2026-12-24 老板口径：本次提交了 attrValue[] 时，每行售卖单位 / 包装规格必填，空 → 指明第几行。
            // 只校验「本次提交」：未提交 attrValue（继承库中旧 SKU）不在此列，不扫描存量。
            if (is_array($parts['attrValue'])) {
                $lineLabel = SkuNameService::rowLabel($si);
                if ($skuUnit === '') {
                    $skuErr[] = $lineLabel . '售卖单位不能为空';
                }
                if ($skuBoxSpec === '') {
                    $skuErr[] = $lineLabel . '包装规格不能为空';
                }
            }
            if ($skuUnit === '') $skuUnit = SkuUnitService::clean($unitName, SkuUnitService::UNIT_MAX);
            if ($skuBoxSpec === '') $skuBoxSpec = SkuUnitService::clean($boxSpecFallback, SkuUnitService::BOX_SPEC_MAX);
            $n = $si + 1;

            if ($price < 0) {
                $skuErr[] = 'SKU ' . $n . ' 售价不能为负数';
            }
            if ($price > self::ADMIN_PRICE_MAX) {
                $skuErr[] = 'SKU ' . $n . ' 售价超出上限';
            }
            if ($cost < 0) {
                $skuErr[] = 'SKU ' . $n . ' 红线价不能为负数';
            }
            if ($cost > self::ADMIN_PRICE_MAX) {
                $skuErr[] = 'SKU ' . $n . ' 红线价超出上限';
            }
            if ($otPrice < 0) {
                $skuErr[] = 'SKU ' . $n . ' 划线价不能为负数';
            }
            if ($otPrice > self::ADMIN_PRICE_MAX) {
                $skuErr[] = 'SKU ' . $n . ' 划线价超出上限';
            }
            if ($stock < 0 || $stock > self::ADMIN_STOCK_MAX) {
                $skuErr[] = 'SKU ' . $n . ' 库存范围应为 0–' . self::ADMIN_STOCK_MAX;
            }
            if ($barCode !== '' && !preg_match('/^\d{13}$/', $barCode)) {
                $skuErr[] = 'SKU ' . $n . ' 69 码必须是 13 位数字（或留空）';
            }
            if ($image !== '') {
                if (mb_strlen($image) > 128) {
                    $skuErr[] = 'SKU ' . $n . ' 图片地址过长（≤128 字符）';
                } elseif (!preg_match('#^(https?://|/)#i', $image)) {
                    $skuErr[] = 'SKU ' . $n . ' 图片地址格式错误';
                }
            }
            if ($weight < 0) {
                $skuErr[] = 'SKU ' . $n . ' 重量不能为负数';
            }
            if ($volume < 0) {
                $skuErr[] = 'SKU ' . $n . ' 体积不能为负数';
            }

            $skuRowOut = [
                'detail' => $detail,
                'sku' => $skuStr,
                'price' => $price,
                'cost' => $cost,
                'ot_price' => $otPrice,
                'stock' => $stock,
                'bar_code' => $barCode,
                'image' => $image,
                'weight' => $weight,
                'volume' => $volume,
                'is_default_select' => $isDefault,
                'is_show' => $isShow,
            ];
            if ($skuUnitColsReady) {
                $skuRowOut['unit'] = $skuUnit;
                $skuRowOut['box_spec'] = $skuBoxSpec;
            }
            $skus[] = $skuRowOut;
        }
        if (!$skus) {
            $skuErr[] = '请至少添加 1 个可售规格（SKU）';
        } elseif (count($skus) > self::ADMIN_SKU_MAX) {
            $skuErr[] = 'SKU 数量不能超过 ' . self::ADMIN_SKU_MAX . ' 个';
        }
        if ($specType === 0 && count($skus) > 1) {
            $skuErr[] = '单规格商品属性错误';
        }
        // 默认选中：未指定则首行默认；多行同时默认时保留首个
        $hasDefault = false;
        foreach ($skus as &$sk) {
            if ((int)$sk['is_default_select'] === 1) {
                if ($hasDefault) {
                    $sk['is_default_select'] = 0;
                } else {
                    $hasDefault = true;
                }
            }
        }
        unset($sk);
        if (!$hasDefault && $skus) {
            $skus[0]['is_default_select'] = 1;
        }
        if ($skuErr) {
            $errors['attrValue'] = implode('；', array_values(array_unique($skuErr)));
        }

        // ---------------- 3.5 1.0.274 自定义规格标记（P2 元数据；不改 SKU/价格/库存/提交校验） ----------------
        // 显式提交 custom_specs（管理端接口）→ 仅保留当前规格值中合法项；
        // 未提交（管理端表单/仅改价）→ 保留库中旧标记 ∩ 当前规格值（规格删除自动失效；旧非标永不写入）。
        $specValues = [];
        if ($specType === 1) {
            foreach ($attrGroups as $gv) {
                foreach (($gv['detail'] ?? []) as $gd) {
                    $sv = trim((string)($gd['value'] ?? ''));
                    if ($sv !== '') $specValues[$sv] = true;
                }
            }
        }
        $curCustom = $isUpdate ? self::decodeCustomSpecs($curExt['custom_specs'] ?? '') : [];
        $customIn = null;
        if (array_key_exists('custom_specs', $p)) {
            $customIn = $p['custom_specs'];
        } elseif (isset($p['frozen_attrs']) && is_array($p['frozen_attrs']) && array_key_exists('custom_specs', $p['frozen_attrs'])) {
            $customIn = $p['frozen_attrs']['custom_specs'];
        }
        $customSpecs = $this->filterCustomSpecs($customIn !== null ? $customIn : $curCustom, array_keys($specValues));

        // ---------------- 4. 配送 / 议价 / 起批 / 限购 ----------------
        $deliveryWayRaw = array_key_exists('delivery_way', $p)
            ? $p['delivery_way']
            : ($isUpdate ? ($curP['delivery_way'] ?? null) : null);
        $this->adminNormalizeDeliveryWay($deliveryWayRaw);
        // 2026-12-27：先只支持同城配送（到店自提 / 快递下架隐藏）；旧提交值统一落为 [3]
        $deliveryWay = [3];
        if (array_diff($deliveryWay, self::ADMIN_DELIVERY_WAYS)) {
            $errors['delivery_way'] = '配送方式不正确（仅支持 1=到店自提 / 2=快递 / 3=同城配送）';
        }
        if (array_key_exists('delivery_free', $p) && (int)$p['delivery_free'] === 0) {
            $errors['delivery_free'] = '当前仅支持包邮商品（非包邮/运费模板将在后续版本支持）';
        }
        $deliveryFree = 1;
        $tempId = 0;

        $isNegRaw = $pv('is_price_negotiable', 0);
        $isNegotiable = (int)$isNegRaw === 1 ? 1 : 0;
        if (!in_array((int)$isNegRaw, [0, 1], true)) {
            $errors['is_price_negotiable'] = '是否价格面议仅支持 0 或 1';
        }
        $pntRaw = $isUpdate ? ($curP['price_negotiable_text'] ?? '') : '';
        if (array_key_exists('price_negotiable_text', $p)) {
            $pntRaw = $p['price_negotiable_text'];
        }
        $pnt = $this->adminNormalizeNegotiableText($pntRaw);
        if ($isNegotiable === 0) {
            $pnt = [];
        }
        if ($pnt && mb_strlen((string)json_encode($pnt, JSON_UNESCAPED_UNICODE)) > 255) {
            $errors['price_negotiable_text'] = '价格面议说明过长（≤255 字符）';
        }

        $onceMin = $pi('once_min_count', $isUpdate ? (int)($curP['once_min_count'] ?? 1) : 1);
        if ($onceMin < 0 || $onceMin > self::ADMIN_STOCK_MAX) {
            $errors['once_min_count'] = '起批量范围应为 0–' . self::ADMIN_STOCK_MAX;
            $onceMin = max(0, $onceMin);
        }
        $payLimit = $pi('pay_limit', $isUpdate ? (int)($curP['pay_limit'] ?? 0) : 0);
        if (!in_array($payLimit, [0, 1, 2], true)) {
            $errors['pay_limit'] = '限购类型错误';
            $payLimit = 0;
        }
        $onceMax = $pi('once_max_count', $isUpdate ? (int)($curP['once_max_count'] ?? 0) : 0);
        if ($payLimit === 0) {
            $onceMax = 0;
        } elseif ($onceMax < $onceMin) {
            if ($onceMax === 0) {
                $onceMax = $onceMin;
            } else {
                $errors['once_max_count'] = '限购数量不能小于最少购买件数';
            }
        }

        // ---------------- 5. 红线价 / 最低批发价（遗留兼容字段）/ 售价（提交强制） ----------------
        // 1.0.273：旧最低批发价（min_price）已随「最低销售价/第二档加价」从 1.0.273 小程序删除，属遗留兼容字段。
        //  - 未显式传入：不再继承旧值、不再参与红线/售价校验；保存时主表/SKU min_price 归 0（避免旧隐藏值继续拦截
        //    后续编辑/提交，如旧 506 改低 1 件价）；新建默认 0；
        //  - 显式传入：保持兼容校验（范围；提交时 min_price≥最低成本、≤最低对外批发价）与落库（旧 PC/管理后台
        //    ProductForm 的「最低批发价（兼容）」字段仍可透传；传 0/空即清零）。
        $minPriceExplicit = array_key_exists('min_price', $p);
        $minPrice = $minPriceExplicit ? round((float)$pv('min_price', 0), 2) : 0;
        if ($minPriceExplicit && ($minPrice < 0 || $minPrice > self::ADMIN_PRICE_MAX)) {
            $errors['min_price'] = '最低批发价范围应为 0–' . self::ADMIN_PRICE_MAX;
            $minPrice = 0;
        }
        $priceRef = 0.0;
        $costRef = 0.0;
        if ($skus) {
            $priceRef = (float)min(array_map(function ($s) { return (float)$s['price']; }, $skus));
            $costRef = (float)min(array_map(function ($s) { return (float)$s['cost']; }, $skus));
        }
        if ($submit === 1 && $skus) {
            $priceErrs = [];
            foreach ($skus as $si => $sk) {
                $n = $si + 1;
                if ((float)$sk['price'] <= 0) {
                    $priceErrs[] = 'SKU ' . $n . ' 售价必须大于 0';
                }
                  if ((float)$sk['cost'] <= 0) {
                      $priceErrs[] = 'SKU ' . $n . ' 请先设置红线价（供货价）';
                  }
                  // 2026-12-16：售价低于成本（负毛利）不再作为提交错误；审核端红标 + 平台人工确认。
            }
            if ($priceErrs) {
                $errors['cost'] = implode('；', array_values(array_unique($priceErrs)));
            }
            if ($minPriceExplicit && $minPrice > 0) {
                if ($costRef > 0 && $minPrice < $costRef) {
                    $errors['min_price'] = '最低批发价不能低于红线价';
                } elseif ($priceRef > 0 && $minPrice > $priceRef) {
                    $errors['min_price'] = '售价不能低于最低批发价';
                }
            }
        }

        // ---------------- 6. 按件数档位价（2026-12-23 已停用） ----------------
        // 老板拍板取消多档位价：旧后台/旧客户端提交的 tiers 一律忽略——不校验、不落库、不报错。
        // 历史档位数据保留归档；商品对外只按各规格售价成交。
        $tiersProvided = false;
        $tiersFinal = [];
        // ---------------- 7. 冻品 / 仓储（frozen_attrs + box_spec） ----------------
        $frozenLimits = [
            'variety' => 64,
            'brand_name' => 64,
            'standard_no' => 64,
            'shelf_life' => 64,
            'storage_temp' => 64,
            'exec_standard' => 64,
            'glaze_rate' => 32,
            'box_spec' => 64,
        ];
        $frozen = [];
        foreach (array_keys($frozenLimits) as $fk) {
            $frozen[$fk] = (string)($curExt[$fk] ?? '');
        }
        $frozenIn = (isset($p['frozen_attrs']) && is_array($p['frozen_attrs'])) ? $p['frozen_attrs'] : [];
        foreach (array_keys($frozenLimits) as $fk) {
            if (!array_key_exists($fk, $frozenIn) && array_key_exists($fk, $p)) {
                $frozenIn[$fk] = $p[$fk]; // 兼容表单把 shelf_life/storage_temp/box_spec 放 product 顶层
            }
            if (array_key_exists($fk, $frozenIn)) {
                $frozen[$fk] = is_scalar($frozenIn[$fk]) ? trim((string)$frozenIn[$fk]) : '';
            }
        }
        foreach ($frozenLimits as $fk => $max) {
            if (mb_strlen($frozen[$fk]) > $max) {
                $errors['frozen_attrs.' . $fk] = (self::ADMIN_FROZEN_NAMES[$fk] ?? $fk) . '不能超过 ' . $max . ' 个字';
            }
        }

        // ---------------- 8. 合规（5+2：必填 5 项 + 选填 SC/执行标准/包装图 + 进口单证） ----------------
        // 外部 key：storage（映射 ext.storage_temp）/exec_standard/box_spec/shelf_life；兼容旧 FROZEN（storage_temp/exec_standard/shelf_life/box_spec）与顶层。
        // 旧 SP/Portal（P1b 旧表单）只传 legacy 字段时：从 frozen_attrs.storage_temp / 顶层 / 既有 ext 回填 storage，避免旧入口误报缺项。
        $curComp = [
            'net_content' => (string)($curExt['net_content'] ?? ''),
            'shelf_life' => (string)($curExt['shelf_life'] ?? ''),
            'storage' => (string)($curExt['storage_temp'] ?? ''),
            'exec_standard' => (string)($curExt['exec_standard'] ?? ''),
            'origin' => (string)($curExt['origin'] ?? ''),
            'is_import' => (int)($curExt['is_import'] ?? 0) === 1 ? 1 : 0,
            'import_docs' => (string)($curExt['import_docs'] ?? ''),
            'producer' => (string)($curExt['producer'] ?? ''),
            'license_no' => (string)($curExt['license_no'] ?? ''),
            'packaging_image' => (string)($curExt['packaging_image'] ?? ''),
            'box_spec' => (string)($curExt['box_spec'] ?? ''),
        ];
        $compIn = (isset($p['compliance']) && is_array($p['compliance'])) ? $p['compliance'] : [];
        foreach (array_keys($curComp) as $ck) {
            if (!array_key_exists($ck, $compIn) && array_key_exists($ck, $p)) {
                $compIn[$ck] = $p[$ck]; // 兼容顶层
            }
        }
        // legacy 回填：无 storage 时，compliance.storage_temp / 顶层 storage_temp / frozen_attrs.storage_temp → storage
        if (!array_key_exists('storage', $compIn)) {
            if (array_key_exists('storage_temp', $compIn)) {
                $compIn['storage'] = $compIn['storage_temp'];
            } elseif (array_key_exists('storage_temp', $p)) {
                $compIn['storage'] = $p['storage_temp'];
            } elseif (array_key_exists('storage_temp', $frozenIn)) {
                $compIn['storage'] = $frozenIn['storage_temp'];
            }
        }
        if (!array_key_exists('exec_standard', $compIn) && array_key_exists('exec_standard', $frozenIn)) {
            $compIn['exec_standard'] = $frozenIn['exec_standard'];
        }
        if (!array_key_exists('shelf_life', $compIn) && array_key_exists('shelf_life', $frozenIn)) {
            $compIn['shelf_life'] = $frozenIn['shelf_life'];
        }
        if (!array_key_exists('box_spec', $compIn) && array_key_exists('box_spec', $frozenIn)) {
            $compIn['box_spec'] = $frozenIn['box_spec'];
        }
        $compliance = $curComp;
        foreach (array_keys($curComp) as $ck) {
            if (array_key_exists($ck, $compIn)) {
                $compliance[$ck] = $compIn[$ck];
            }
        }
        $compliance['is_import'] = ((int)($compliance['is_import'] ?? 0) === 1) ? 1 : 0;
        $compLimits = [
            'net_content' => 64, 'shelf_life' => 64, 'storage' => 64, 'exec_standard' => 64,
            'origin' => 64, 'import_docs' => 500, 'producer' => 128, 'license_no' => 64,
            'packaging_image' => 500, 'box_spec' => 64,
        ];
        foreach ($compLimits as $ck => $max) {
            $compliance[$ck] = trim((string)($compliance[$ck] ?? ''));
            if (mb_strlen($compliance[$ck]) > $max) {
                $errors['compliance.' . $ck] = (self::ADMIN_COMPLIANCE_NAMES[$ck] ?? $ck) . '不能超过 ' . $max . ' 个字';
            }
        }
        // 合规与冻品同列同步（保存时 saveFrozen + saveCompliance 写同一列，值保持一致）
        $frozen['shelf_life'] = $compliance['shelf_life'];
        $frozen['storage_temp'] = $compliance['storage'];
        $frozen['exec_standard'] = $compliance['exec_standard'];
        $frozen['box_spec'] = $compliance['box_spec'];
        $compValues = [
            'net_content' => $compliance['net_content'],
            'shelf_life' => $compliance['shelf_life'],
            'storage' => $compliance['storage'],
            'exec_standard' => $compliance['exec_standard'],
            'origin' => $compliance['origin'],
            'producer' => $compliance['producer'],
            'license_no' => $compliance['license_no'],
            'packaging_image' => $compliance['packaging_image'],
            'box_spec' => $compliance['box_spec'],
            'is_import' => $compliance['is_import'],
            'import_docs' => $compliance['import_docs'],
        ];
        $schemaSvc = app()->make(\app\common\services\meishida\ProductSchemaService::class);
        $reqCompRaw = array_merge($schemaSvc->requiredComplianceFields(), $schemaSvc->conditionalRequiredFields($compValues));
        $missingComplianceKeys = [];
        foreach (array_values(array_unique($reqCompRaw)) as $ck) {
            $v = $compValues[$ck] ?? '';
            if ($v === null || trim((string)$v) === '') {
                $missingComplianceKeys[] = $ck;
            }
        }
        if ($submit === 1 && $missingComplianceKeys) {
            $plain = [];
            $detail = [];
            foreach ($missingComplianceKeys as $ck) {
                if ($ck === 'import_docs') {
                    $detail['compliance.import_docs'] = '进口商品需填写报关单/检疫证明';
                    continue;
                }
                $name = self::ADMIN_COMPLIANCE_NAMES[$ck] ?? $ck;
                $plain[] = $name;
                $detail['compliance.' . $ck] = $name . '必填';
            }
            if ($plain) {
                $errors['compliance'] = '还有必填项未填：' . implode('、', $plain);
            }
            foreach ($detail as $k => $v) {
                $errors[$k] = $v;
            }
        }

        // ---------------- 9. 类目属性 ----------------
        $curAttrs = $isUpdate ? ($state['attrs'] ?? []) : [];
        if (is_array($parts['product']['attrs'] ?? null)) {
            $attrsIn = $parts['product']['attrs'];
        } elseif (is_array($p['attrs'] ?? null)) {
            $attrsIn = $p['attrs'];
        } else {
            $attrsIn = null;
        }
        $attrsFinal = $curAttrs;
        $attrsClean = [];
        $attrValErr = [];
        if (is_array($attrsIn)) {
            foreach ($attrsIn as $ak => $av) {
                $rawKey = (string)$ak;
                $key = preg_replace('/[^a-z0-9_]/i', '', $rawKey);
                if ($key === '') {
                    if (trim($rawKey) !== '') {
                        $attrValErr[] = '类目属性 key 仅支持字母/数字/下划线：' . $rawKey;
                    }
                    continue;
                }
                if (strlen($key) > 48) {
                    $attrValErr[] = '类目属性 key 过长（≤48 字符）：' . $key;
                    continue;
                }
                if (is_array($av)) {
                    $val = (string)json_encode($av, JSON_UNESCAPED_UNICODE);
                } elseif (is_bool($av)) {
                    $val = $av ? '1' : '0';
                } elseif ($av === null) {
                    $val = '';
                } else {
                    $val = trim((string)$av);
                }
                if (mb_strlen($val) > 255) {
                    $attrValErr[] = '类目属性值过长：' . $key . '（≤255 字）';
                    continue;
                }
                $attrsClean[$key] = $val;
                $attrsFinal[$key] = $val;
            }
        }
        $attrTplList = [];
        if ($cateId > 0 && $cateRow) {
            try {
                $tpl = app()->make(\app\common\services\meishida\AttrTemplateService::class)
                    ->forCate($cateId, ['is_import' => $compliance['is_import']]);
                $attrTplList = $tpl['list'] ?? [];
            } catch (\Throwable $e) {
                $attrTplList = [];
            }
        }
        $missingAttrNames = [];
        if ($submit === 1 && $attrTplList) {
            foreach ($attrTplList as $tplItem) {
                if ((int)($tplItem['required'] ?? 0) !== 1) {
                    continue;
                }
                $key = (string)($tplItem['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                if (trim((string)($attrsFinal[$key] ?? '')) === '') {
                    $missingAttrNames[] = (string)($tplItem['name'] ?? $key);
                }
            }
        }
        $tplKeys = [];
        foreach ($attrTplList as $tplItem) {
            $tk = (string)($tplItem['key'] ?? '');
            if ($tk !== '') {
                $tplKeys[] = $tk;
            }
        }
        if ($missingAttrNames) {
            $msg = '类目属性必填项未填：' . implode('、', array_values(array_unique($missingAttrNames)));
            $errors['attrs'] = isset($errors['attrs']) ? $errors['attrs'] . '；' . $msg : $msg;
        }
        if ($attrValErr) {
            $msg = implode('；', array_values(array_unique($attrValErr)));
            $errors['attrs'] = isset($errors['attrs']) ? $errors['attrs'] . '；' . $msg : $msg;
        }

        // ---------------- 10. 图片 / 视频 / 内容 / 参数 ----------------
        $curImages = $isUpdate ? $this->adminParseSlider($curP) : [];
        $curMain = ($isUpdate && trim((string)($curP['image'] ?? '')) !== '') ? [trim((string)$curP['image'])] : [];
        $curOthers = array_values(array_diff($curImages, $curMain));
        $mainIn = array_key_exists('images_main', $p) ? $this->adminStringList($p['images_main']) : null;
        $detailIn = array_key_exists('images_detail', $p) ? $this->adminStringList($p['images_detail']) : null;
        $shotIn = array_key_exists('images_shot', $p) ? $this->adminStringList($p['images_shot']) : null;
        if ($mainIn === null) {
            $mainIn = $curMain;
        }
        if ($detailIn === null) {
            $detailIn = ($shotIn === null && $isUpdate) ? $curOthers : [];
        }
        if ($shotIn === null) {
            $shotIn = [];
        }
        if (count($mainIn) < 1) {
            $errors['images_main'] = '至少上传 1 张主图';
        } elseif (count($mainIn) > 3) {
            $errors['images_main'] = '主图最多 3 张';
        }
        if (count($detailIn) > 9) {
            $errors['images_detail'] = '详情图最多 9 张';
        }
        if (count($shotIn) > 3) {
            $errors['images_shot'] = '实拍图最多 3 张';
        }
        $mainImgErr = [];
        foreach ($mainIn as $u) {
            if (mb_strlen($u) > 128) {
                $mainImgErr[] = '图片地址过长（主图 ≤128 字符）';
            } elseif (!preg_match('#^(https?://|/)#i', $u)) {
                $mainImgErr[] = '图片地址格式错误（主图）';
            }
        }
        if ($mainImgErr && !isset($errors['images_main'])) {
            $errors['images_main'] = implode('；', array_values(array_unique($mainImgErr)));
        }
        foreach (['detail' => $detailIn, 'shot' => $shotIn] as $slot => $list) {
            foreach ($list as $u) {
                if (mb_strlen($u) > 500) {
                    $errors['images_' . $slot] = '图片地址过长（≤500 字符）';
                } elseif (!preg_match('#^(https?://|/)#i', $u)) {
                    $errors['images_' . $slot] = '图片地址格式错误';
                }
            }
        }
        $slider = [];
        foreach (array_merge($mainIn, $detailIn, $shotIn) as $u) {
            if ($u !== '' && !in_array($u, $slider, true)) {
                $slider[] = $u;
            }
        }
        if (mb_strlen(implode(',', $slider)) > 2000) {
            $errors['images_detail'] = '图片地址总长度超过 2000 字符，请减少图片数量';
        }

        $contentIn = array_key_exists('content_text', $p) ? (string)$p['content_text'] : null;
        if ($contentIn === null) {
            $contentIn = $isUpdate ? $this->contentToText((string)($state['content'] ?? '')) : '';
        }
        $contentNorm = $this->trimContentLines($contentIn);
        if (mb_strlen($contentNorm) > self::CONTENT_MAX) {
            $errors['content_text'] = '商品详情不能超过 ' . self::CONTENT_MAX . ' 字';
        }

        $videoLink = $ps('video_link');
        if (mb_strlen($videoLink) > 200) {
            $errors['video_link'] = '视频地址不能超过 200 个字符';
        } elseif ($videoLink !== '' && !preg_match('#^(https?://|/)#i', $videoLink)) {
            $errors['video_link'] = '视频地址格式错误';
        }
        $videoCover = $ps('video_cover');
        if (mb_strlen($videoCover) > 255) {
            $errors['video_cover'] = '视频封面地址不能超过 255 个字符';
        } elseif ($videoCover !== '' && !preg_match('#^(https?://|/)#i', $videoCover)) {
            $errors['video_cover'] = '视频封面地址格式错误';
        }

        $curParams = [
            'advantage' => (string)($curExt['product_advantage'] ?? ''),
            'fit_store' => (string)($curExt['fit_store'] ?? ''),
            'recommend' => (string)($curExt['recommend_way'] ?? ''),
        ];
        $ppIn = (isset($p['product_params']) && is_array($p['product_params'])) ? $p['product_params'] : [];
        $productParams = $curParams;
        foreach (array_keys($curParams) as $pk) {
            if (array_key_exists($pk, $ppIn)) {
                $productParams[$pk] = is_scalar($ppIn[$pk]) ? trim((string)$ppIn[$pk]) : '';
            }
        }
        foreach (['advantage' => '产品优势', 'fit_store' => '适合门店', 'recommend' => '推荐做法'] as $pk => $pn) {
            if (mb_strlen($productParams[$pk]) > 200) {
                $errors['product_params.' . $pk] = $pn . '不能超过 200 个字';
            }
        }

        // ---------------- 11. 69 码（主表） ----------------
        $barExplicit = array_key_exists('bar_code', $p);
        $barCode = $ps('bar_code');
        if ($barCode !== '' && !preg_match('/^\d{13}$/', $barCode)) {
            if ($barExplicit || $submit === 1) {
                $errors['bar_code'] = '69 码必须是 13 位数字（或留空）';
                if ($barExplicit) {
                    $barCode = '';
                }
            }
        }
        if ($barCode === '') {
            foreach ($skus as $sk) {
                if ((string)$sk['bar_code'] !== '') {
                    $barCode = (string)$sk['bar_code'];
                    break;
                }
            }
        }

        // ---------------- 12. restricted 模式强校验 ----------------
        if ($isUpdate && $mode === 'restricted') {
            $restrictMsg = '受限模式不能修改商品分类或规格/SKU 结构；请使用完整编辑';
            $curSpecType = (int)($curP['spec_type'] ?? 0);
            $curCateId = (int)($curP['cate_id'] ?? 0);
            $curCateCode = trim((string)($curP['cate_code'] ?? ''));
            $curSkus = $state['skus'] ?? [];
            if ($specType !== $curSpecType) {
                $errors['spec_type'] = $restrictMsg;
            }
            if ($cateId !== $curCateId) {
                $errors['cate_id'] = $restrictMsg;
            }
            if ($cateCode !== '' && $curCateCode !== '' && $cateCode !== $curCateCode) {
                $errors['cate_code'] = $restrictMsg;
            }
            if (count($curSkus) === 0) {
                $errors['attrValue'] = '该商品暂无规格/SKU，请使用完整编辑先补全规格与 SKU';
            } else {
                $curSkuList = [];
                foreach ($curSkus as $cs) {
                    $curSkuList[] = (string)$cs['sku'];
                }
                $newSkuList = [];
                foreach ($skus as $ns) {
                    $newSkuList[] = (string)$ns['sku'];
                }
                $a = $curSkuList;
                $b = $newSkuList;
                sort($a);
                sort($b);
                if ($a !== $b) {
                    $errors['attrValue'] = $restrictMsg;
                }
                if ($specType === 1 && $this->attrSignature($state['attr'] ?? []) !== $this->attrSignature($attrGroups)) {
                    $errors['attr'] = $restrictMsg;
                }
            }
        }

        // ---------------- 13. 组装 normalized payload（给 normalizeProductParams） ----------------
        $normalized = [
            'store_name' => $storeName,
            'store_info' => $storeInfo,
            'keyword' => $keyword,
            'unit_name' => $unitName,
            'cate_id' => $cateId,
            'spec_type' => $specType,
            'image' => (string)($mainIn[0] ?? ''),
            'slider_image' => $slider,
            'content_text' => $contentNorm,
            'attr' => $attrGroups,
            'attrValue' => $skus,
            'video_link' => $videoLink,
            'delivery_way' => $deliveryWay,
            'delivery_free' => $deliveryFree,
            'temp_id' => $tempId,
            'pay_limit' => $payLimit,
            'once_min_count' => $onceMin,
            'once_max_count' => $onceMax,
            'is_price_negotiable' => $isNegotiable,
            'price_negotiable_text' => $pnt,
            'is_show' => $isUpdate ? (int)($curP['is_show'] ?? 0) : 0,
            'mer_cate_id' => [],
            'type' => 0,
            'product_type' => 0,
            'mer_labels' => [],
            'is_gift_bag' => 0,
            'brand_id' => 0,
        ];
        if ($cateCode !== '') {
            $normalized['cate_code'] = $cateCode;
        }
        if ($isUpdate) {
            // 保留未在代录表单中的商品字段，避免复用小程序 edit 路径时被默认值重置
            $normalized['mer_labels'] = $this->adminDecodeLabels($curP['labels'] ?? '');
            $normalized['is_gift_bag'] = (int)($curP['is_gift_bag'] ?? 0);
            $normalized['brand_id'] = (int)($curP['brand_id'] ?? 0);
            $normalized['rank'] = (int)($curP['rank'] ?? 0);
            $normalized['sort'] = (int)($curP['sort'] ?? 0);
            $normalized['is_good'] = (int)($curP['is_good'] ?? 0);
            $normalized['integral_rate'] = isset($curP['integral_rate']) ? (int)$curP['integral_rate'] : -1;
            $normalized['refund_switch'] = (int)($curP['refund_switch'] ?? 0);
            $normalized['mer_form_id'] = (int)($curP['mer_form_id'] ?? 0);
            $normalized['guarantee_template_id'] = (int)($curP['guarantee_template_id'] ?? 0);
            $normalized['extension_type'] = (int)($curP['extension_type'] ?? 0);
            $normalized['svip_price_type'] = (int)($curP['svip_price_type'] ?? 0);
            $normalized['member_price_setting'] = (int)($curP['member_price_setting'] ?? 0);
            $normalized['rate'] = (float)($curP['rate'] ?? 5);
            $normalized['active_id'] = (int)($curP['active_id'] ?? 0);
            $goodIds = trim((string)($curP['good_ids'] ?? ''));
            $normalized['good_ids'] = $goodIds !== '' ? array_values(array_filter(array_map('intval', explode(',', $goodIds)))) : [];
            $couponIds = trim((string)($curP['give_coupon_ids'] ?? ''));
            $normalized['give_coupon_ids'] = $couponIds !== '' ? array_values(array_filter(array_map('intval', explode(',', $couponIds)))) : [];
            $normalized['activity_label_ids'] = (string)($curP['activity_label_ids'] ?? '');
            $normalized['bar_code_number'] = (string)($curP['bar_code_number'] ?? '');
            $normalized['auto_off_time'] = '';
        }

        // ---------------- 14. diff / changed_fields ----------------
        $diff = [];
        $diffFields = [];
        if ($isUpdate) {
            $cmp = [
                'store_name' => [(string)($curP['store_name'] ?? ''), $storeName],
                'store_info' => [(string)($curP['store_info'] ?? ''), $storeInfo],
                'keyword' => [(string)($curP['keyword'] ?? ''), $keyword],
                'unit_name' => [(string)($curP['unit_name'] ?? ''), $unitName],
                'cate_id' => [(int)($curP['cate_id'] ?? 0), $cateId],
                'cate_code' => [(string)($curP['cate_code'] ?? ''), $cateCode],
                'spec_type' => [(int)($curP['spec_type'] ?? 0), $specType],
                'delivery_way' => [implode(',', $this->adminNormalizeDeliveryWay($curP['delivery_way'] ?? '')), implode(',', $deliveryWay)],
                'is_price_negotiable' => [(int)($curP['is_price_negotiable'] ?? 0), $isNegotiable],
                'price' => [number_format((float)($curP['price'] ?? 0), 2, '.', ''), number_format($priceRef, 2, '.', '')],
                'cost' => [number_format((float)($curP['cost'] ?? 0), 2, '.', ''), number_format($costRef, 2, '.', '')],
                'min_price' => [number_format((float)($curP['min_price'] ?? 0), 2, '.', ''), number_format($minPrice, 2, '.', '')],
                'bar_code' => [(string)($curP['bar_code'] ?? ''), $barCode],
                'image' => [(string)($curP['image'] ?? ''), (string)($mainIn[0] ?? '')],
                'slider_image' => [implode(',', $curImages), implode(',', $slider)],
                'content_text' => [$this->contentToText((string)($state['content'] ?? '')), $contentNorm],
                'video_link' => [(string)($curP['video_link'] ?? ''), $videoLink],
                'video_cover' => [(string)($curExt['video_cover'] ?? ''), $videoCover],
                'sku_count' => [count($state['skus'] ?? []), count($skus)],
                'attr' => [$this->attrSignature($state['attr'] ?? []), $this->attrSignature($attrGroups)],
                'custom_specs' => [implode(',', $curCustom), implode(',', $customSpecs)],
            ];
            foreach (['net_content', 'shelf_life', 'storage', 'exec_standard', 'origin', 'producer', 'license_no', 'packaging_image', 'import_docs', 'box_spec'] as $ck) {
                $col = $this->complianceColumn($ck);
                $cmp['compliance.' . $ck] = [(string)($curExt[$col] ?? ''), (string)$compliance[$ck]];
            }
            $cmp['compliance.is_import'] = [(int)($curExt['is_import'] ?? 0), (int)$compliance['is_import']];
            foreach (array_keys($frozenLimits) as $fk) {
                // storage_temp/exec_standard/shelf_life/box_spec 已随 compliance 同列同步比较，避免重复 diff
                if (in_array($fk, ['shelf_life', 'storage_temp', 'exec_standard', 'box_spec'], true)) continue;
                $cmp['frozen_attrs.' . $fk] = [(string)($curExt[$fk] ?? ''), (string)$frozen[$fk]];
            }
            foreach (['advantage' => 'product_advantage', 'fit_store' => 'fit_store', 'recommend' => 'recommend_way'] as $pk => $col) {
                $cmp['product_params.' . $pk] = [(string)($curExt[$col] ?? ''), (string)$productParams[$pk]];
            }
            foreach ($cmp as $field => $pair) {
                if ((string)$pair[0] !== (string)$pair[1]) {
                    $diffFields[] = $field;
                    $diff[$field] = ['old' => $pair[0], 'new' => $pair[1]];
                }
            }
            // 2026-12-23 取消多档位价：待审核差异不再比对档位（历史档位不参与审核判定）
            // 类目属性摘要
            $curAttrEffective = $state['attrs'] ?? [];
            $changedAttrs = [];
            foreach ($attrsClean as $ak => $av) {
                $old = (string)($curAttrEffective[$ak] ?? '');
                if ($old !== (string)$av) {
                    $changedAttrs[$ak] = ['old' => $old, 'new' => (string)$av];
                }
            }
            if ($changedAttrs) {
                $diffFields[] = 'attrs';
                $diff['attrs'] = $changedAttrs;
            }
            // 截断超长 diff 值（避免日志过大）
            foreach ($diff as $dk => $dv) {
                if (is_array($dv) && isset($dv['old'], $dv['new'])) {
                    $diff[$dk] = [
                        'old' => is_scalar($dv['old']) ? mb_substr((string)$dv['old'], 0, 300) : $dv['old'],
                        'new' => is_scalar($dv['new']) ? mb_substr((string)$dv['new'], 0, 300) : $dv['new'],
                    ];
                }
            }
        }
        $changedFields = [];
        foreach (['store_name', 'store_info', 'keyword', 'unit_name', 'cate_id', 'cate_code', 'spec_type', 'delivery_way', 'is_price_negotiable', 'min_price', 'bar_code', 'video_link', 'video_cover', 'content_text'] as $fk) {
            if (array_key_exists($fk, $p)) {
                $changedFields[] = $fk;
            }
        }
        foreach (['attr', 'attrValue', 'tiers'] as $fk) {
            if ($parts[$fk] !== null) {
                $changedFields[] = $fk;
            }
        }
        foreach (['images_main', 'images_detail', 'images_shot', 'compliance', 'frozen_attrs', 'attrs', 'product_params'] as $fk) {
            if (array_key_exists($fk, $p)) {
                $changedFields[] = $fk;
            }
        }
        if (!$changedFields && $isUpdate) {
            $changedFields = $diffFields;
        }
        $changedFields = array_values(array_unique($changedFields));

        // ---------------- 15. warnings（草稿提示；不阻断保存） ----------------
        if ($missingComplianceKeys) {
            $warnNames = [];
            foreach ($missingComplianceKeys as $ck) {
                $warnNames[] = self::ADMIN_COMPLIANCE_NAMES[$ck] ?? $ck;
            }
            $warnings[] = '缺合规：' . implode('、', array_values(array_unique($warnNames)));
        }
        if ($missingAttrNames) {
            $warnings[] = '未填类目属性：' . implode('、', array_values(array_unique($missingAttrNames)));
        }
        // 2026-12-16：起订 1 件档由对外批发价自动生成，不再按四类客户提示"未填档位价"；
        // 更多件数档为选填（草稿可后补），提交时若缺成本/合规/售价等仍由 errors 拦截。
        if ($submit === 0) {
            $zeroPrice = [];
            $noCost = [];
            foreach ($skus as $si => $sk) {
                if ((int)$sk['is_show'] !== 1) {
                    continue;
                }
                if ((float)$sk['price'] <= 0) {
                    $zeroPrice[] = $si + 1;
                }
                if ((float)$sk['cost'] <= 0) {
                    $noCost[] = $si + 1;
                }
            }
            if ($zeroPrice) {
                $warnings[] = '未设置售价：SKU ' . implode('、', $zeroPrice);
            }
            if ($noCost) {
                $warnings[] = '未设置红线价（供货价）：SKU ' . implode('、', $noCost);
            }
            if ($cateCode === '' && $cateId > 0) {
                $warnings[] = '未选择 v3 分类（提交审核前需补全）';
            }
        }
        if ($barCode === '') {
            $warnings[] = '未填 69 码（选填，影响资料完整度）';
        }
        if ($submit === 0 && $minPriceExplicit && $minPrice > 0 && $costRef > 0 && $minPrice < $costRef) {
            $warnings[] = '最低批发价低于红线价（提交审核会被拦截）';
        }
        if ($submit === 0 && $minPriceExplicit && $minPrice > 0 && $priceRef > 0 && $minPrice > $priceRef) {
            $warnings[] = '售价低于最低批发价（提交审核会被拦截）';
        }

        return [
            'normalized' => $normalized,
            'product' => [
                'store_name' => $storeName,
                'cate_id' => $cateId,
                'cate_code' => $cateCode,
                'spec_type' => $specType,
                'min_price' => $minPrice,
                'min_price_explicit' => $minPriceExplicit,
                'bar_code' => $barCode,
                'is_show' => $isUpdate ? (int)($curP['is_show'] ?? 0) : 0,
                'delivery_way' => $deliveryWay,
            ],
            'skus' => $skus,
            'tiers' => $tiersProvided ? $tiersFinal : null,
            'tiers_provided' => $tiersProvided,
            'force_tier' => $forceTier,
            'attrs_in' => $attrsClean,
            'attrs_effective' => $attrsFinal,
            'attrs_replace_keys' => is_array($attrsIn) ? array_values(array_unique($tplKeys)) : [],
            'compliance' => $compliance,
            'frozen' => $frozen,
            'custom_specs' => $customSpecs,
            'product_params' => $productParams,
            'video_cover' => $videoCover,
            'warnings' => $warnings,
            'errors' => $errors,
            'diff' => $diff,
            'diff_fields' => $diffFields,
            'changed_fields' => $changedFields,
        ];
    }

    /** 写入后置：档位价/冻品/box_spec/合规/封面/参数/类目属性/主表补充/审核状态/质量分 */
    /**
     * 平台表单生效数据是否存在负毛利（售价<成本 或 任一更多件数档价<成本）；
     * 用于强制走平台人工审核（不可自动通过/自动上架）。
     */
    private function adminEffectiveNegative(array $eff): bool
    {
        $skus = is_array($eff['skus'] ?? null) ? $eff['skus'] : [];
        $product = is_array($eff['product'] ?? null) ? $eff['product'] : [];
        $productCost = (float)($product['cost'] ?? 0);
        // 2026-12-23 取消多档位价：负毛利只看各规格售价，档位价不再参与
        if ($skus) {
            foreach ($skus as $sk) {
                $cost = (float)($sk['cost'] ?? 0);
                if ($cost <= 0) $cost = $productCost;
                if ($cost <= 0) continue;
                $price = (float)($sk['price'] ?? 0);
                if ($price > 0 && $price < $cost - 0.0001) return true;
            }
            return false;
        }
        $price = (float)($product['price'] ?? 0);
        return $productCost > 0 && $price > 0 && $price < $productCost - 0.0001;
    }

    private function adminAfterProductWrite(int $pid, array $eff, int $submit, bool $autoApproved, int $auditStatus, bool $auditRequired, bool $autoApprove, string $now): void
    {
        // 1) 2026-12-23 取消多档位价：不再写 eb_product_tier_price，也不清理历史档位（保留归档）
        // 2) 冻品/仓储 + box_spec
        $this->saveFrozen($pid, $eff['frozen']);
        $this->saveBoxSpec($pid, (string)($eff['frozen']['box_spec'] ?? ''));
        // 3) 合规
        $this->saveCompliance($pid, $eff['compliance']);
        // 3.1) 1.0.274 P2：自定义规格可编辑标记（显式提交→过滤；未提交→保留旧标记∩当前规格值）
        $this->saveCustomSpecs($pid, (array)($eff['custom_specs'] ?? []));
        // 4) 视频封面 / 单品参数
        $this->saveVideoCover($pid, (string)$eff['video_cover']);
        $this->saveProductParams($pid, $eff['product_params']);
        // 5) 类目属性
        $this->saveCategoryAttrs($pid, $eff['attrs_in'], (int)$eff['product']['cate_id'], (array)($eff['attrs_replace_keys'] ?? []));
        // 6) 主表补充：bar_code / min_price / cost（+ SKU min_price）
        $this->adminSyncProductMeta($pid, $eff);
        // 7) 审核状态 / is_show / ext.update_time
        $this->adminApplyAuditState($pid, $submit, $autoApproved, $auditStatus, $auditRequired, $autoApprove, $now);
        // 8) 质量分重算（ext 行已存在）
        try {
            app()->make(\app\common\services\meishida\QualityScoreService::class)->recalc($pid);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('agent product quality recalc fail pid=' . $pid . ': ' . $e->getMessage());
        }
    }

    /** 审核状态 / 上下架 / ext.update_time */
    private function adminApplyAuditState(int $pid, int $submit, bool $autoApproved, int $auditStatus, bool $auditRequired, bool $autoApprove, string $now): void
    {
        if ($submit === 1) {
            if ($autoApproved) {
                Db::name('store_product')->where('product_id', $pid)->update([
                    'is_show' => 1,
                    'status' => 1,
                    'mer_status' => 1,
                    'is_used' => 1,
                ]);
                $this->saveAuditStatus($pid, self::AUDIT_APPROVED, [
                    'audit_time' => $now,
                    'submit_time' => $now,
                    'reject_reason' => '',
                    'update_time' => $now,
                ]);
            } else {
                Db::name('store_product')->where('product_id', $pid)->update(['is_show' => 0]);
                $this->saveAuditStatus($pid, self::AUDIT_PENDING, [
                    'submit_time' => $now,
                    'reject_reason' => '',
                    'update_time' => $now,
                ]);
            }
            return;
        }
        // 保存（不提交）：新建固定草稿；编辑保持原审核/上架状态
        $exists = Db::name(self::EXT_TABLE)->where('product_id', $pid)->find();
        if ($exists) {
            Db::name(self::EXT_TABLE)->where('product_id', $pid)->update(['update_time' => $now]);
        } else {
            $this->saveAuditStatus($pid, self::AUDIT_DRAFT, ['update_time' => $now]);
        }
    }

    /**
     * 主表补充：bar_code / cost / min_price；SKU min_price。
     * 1.0.273：始终写入当前 min_price（未显式传入时为 0，主表/SKU 一并归 0），清除旧隐藏值；
     * 显式传入 >0 时沿用旧行为同步到主表与全部 SKU。
     */
    private function adminSyncProductMeta(int $pid, array $eff): void
    {
        $product = $eff['product'];
        $barCode = (string)($product['bar_code'] ?? '');
        if ($barCode === '') {
            foreach ($eff['skus'] as $sk) {
                if ((string)$sk['bar_code'] !== '') {
                    $barCode = (string)$sk['bar_code'];
                    break;
                }
            }
        }
        $upd = ['bar_code' => $barCode];
        $cost = null;
        foreach ($eff['skus'] as $sk) {
            $c = (float)$sk['cost'];
            if ($cost === null || $c < $cost) {
                $cost = $c;
            }
        }
        if ($cost !== null) {
            $upd['cost'] = round($cost, 2);
        }
        $minPrice = round((float)($product['min_price'] ?? 0), 2);
        $upd['min_price'] = $minPrice;
        Db::name('store_product')->where('product_id', $pid)->update($upd);
        Db::name('store_product_attr_value')->where('product_id', $pid)->update(['min_price' => $minPrice]);
    }

    /** ext.box_spec 显式写入（saveFrozen 的 FROZEN_FIELDS 不含 box_spec） */
    private function saveBoxSpec(int $productId, string $value): void
    {
        $value = trim($value);
        if (mb_strlen($value) > 64) {
            throw new ValidateException('箱规不能超过 64 个字');
        }
        $exists = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        if ($exists) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update(['box_spec' => $value]);
        } else {
            Db::name(self::EXT_TABLE)->insert(['product_id' => $productId, 'box_spec' => $value]);
        }
    }

    /** 类目属性写入：key → attr_id（缺则建 def）+ upsert meishida_product_attr_value；空值删除 */
    private function saveCategoryAttrs(int $productId, array $attrs, int $cateId = 0, array $replaceKeys = []): void
    {
        if (!$attrs && !$replaceKeys) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        foreach ($attrs as $rawKey => $val) {
            $key = preg_replace('/[^a-z0-9_]/i', '', (string)$rawKey);
            if ($key === '') {
                continue;
            }
            $attrId = $this->adminAttrKeyId($key);
            if ($attrId <= 0) {
                continue;
            }
            $exists = Db::name('meishida_product_attr_value')->where('product_id', $productId)
                ->where('attr_id', $attrId)->find();
            $isEmpty = ($val === null || (is_scalar($val) && trim((string)$val) === '') || (is_array($val) && empty($val)));
            if ($isEmpty) {
                if ($exists) {
                    Db::name('meishida_product_attr_value')->where('id', $exists['id'])->delete();
                }
                continue;
            }
            if (is_scalar($val)) {
                $text = trim((string)$val);
                $num = is_numeric($text) ? (float)$text : null;
            } else {
                $text = (string)json_encode($val, JSON_UNESCAPED_UNICODE);
                $num = null;
            }
            $data = ['value_text' => $text, 'value_num' => $num, 'update_time' => $now];
            if ($exists) {
                Db::name('meishida_product_attr_value')->where('id', $exists['id'])->update($data);
            } else {
                Db::name('meishida_product_attr_value')->insert(array_merge([
                    'product_id' => $productId,
                    'attr_id' => $attrId,
                ], $data));
            }
        }
        // 显式提交 attrs 时按「全量替换模板属性」处理：模板内未出现在入参的键 → 删除旧值（便于清空可选属性）
        if ($replaceKeys) {
            $incomingKeys = [];
            foreach ($attrs as $rawKey => $val) {
                $k = preg_replace('/[^a-z0-9_]/i', '', (string)$rawKey);
                if ($k !== '') {
                    $incomingKeys[$k] = true;
                }
            }
            $rows = Db::name('meishida_product_attr_value')->alias('v')
                ->leftJoin('meishida_attr_def d', 'd.attr_id = v.attr_id')
                ->where('v.product_id', $productId)
                ->field('v.id,d.attr_key')->select()->toArray();
            $delIds = [];
            foreach ($rows as $r) {
                $k = (string)($r['attr_key'] ?? '');
                if ($k !== '' && in_array($k, $replaceKeys, true) && !isset($incomingKeys[$k])) {
                    $delIds[] = (int)$r['id'];
                }
            }
            if ($delIds) {
                Db::name('meishida_product_attr_value')->whereIn('id', $delIds)->delete();
            }
        }
    }

    /** 属性 key → attr_id（不存在则建 def；与 SP PortalProductController::attrKeyId 同口径） */
    private function adminAttrKeyId(string $key): int
    {
        $one = Db::name('meishida_attr_def')->where('attr_key', $key)->find();
        if ($one) {
            return (int)$one['attr_id'];
        }
        try {
            return (int)Db::name('meishida_attr_def')->insertGetId([
                'attr_key' => $key,
                'name' => $key,
                'grp' => 'basic',
                'type' => 'text',
                'required_level' => 0,
                'show_in_detail' => 1,
                'sort' => 200,
                'status' => 1,
                'is_custom' => 1,
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $row = Db::name('meishida_attr_def')->where('attr_key', $key)->find();
            return $row ? (int)$row['attr_id'] : 0;
        }
    }

    /** 同步 SPU 状态 + 清缓存（失败只记日志） */
    private function adminSyncSpuAndCache(int $pid): void
    {
        try {
            app()->make(SpuRepository::class)->changeStatus($pid, 0);
        } catch (\Throwable $e) {
            \think\facade\Log::error('agent product spu sync fail pid=' . $pid . ': ' . $e->getMessage());
        }
        try {
            Cache::tag('get_product')->clear();
            cache('_get_content_' . $pid, null);
            Cache::delete('_get_content' . $pid);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('agent product cache clear fail pid=' . $pid . ': ' . $e->getMessage());
        }
    }

    /** 当前 ext 审核状态；无 ext 返回 null */
    private function adminCurrentAuditStatus(int $pid): ?int
    {
        $ext = Db::name(self::EXT_TABLE)->where('product_id', $pid)->find();
        return $ext ? (int)($ext['audit_status'] ?? 0) : null;
    }

    /** 错误聚合：返回顶部 message（去重；最多 3 条 + 计数） */
    private function adminErrorHeadline(array $errors): string
    {
        $msgs = array_values(array_unique(array_filter(array_map('strval', array_values($errors)), 'strlen')));
        if (!$msgs) {
            return '参数错误';
        }
        if (count($msgs) === 1) {
            return $msgs[0];
        }
        $head = array_slice($msgs, 0, 3);
        return implode('；', $head) . (count($msgs) > 3 ? '；等 ' . count($msgs) . ' 项' : '');
    }

    /** SKU 唯一值（与 ProductRepository::setUnique($pid,$sku,0) 确定性一致） */
    private function adminSkuUnique(int $productId, string $sku): string
    {
        return substr(md5($sku . $productId), 12, 11) . '0';
    }

    /** 规格组归一：[{value, detail:[{value}]}]（兼容 DB 行 attr_name/attr_values） */
    private function adminNormalizeAttrGroups($raw): array
    {
        $out = [];
        if (!is_array($raw)) {
            return [];
        }
        foreach ($raw as $g) {
            if (!is_array($g)) {
                continue;
            }
            $name = $g['value'] ?? ($g['attr_name'] ?? '');
            $name = is_scalar($name) ? trim((string)$name) : '';
            $detail = [];
            if (isset($g['detail']) && is_array($g['detail'])) {
                foreach ($g['detail'] as $d) {
                    $v = is_array($d) ? ($d['value'] ?? '') : $d;
                    $v = is_scalar($v) ? trim((string)$v) : '';
                    if ($v !== '') {
                        $detail[] = ['value' => $v];
                    }
                }
            } elseif (isset($g['attr_values'])) {
                foreach (explode('-!-', (string)$g['attr_values']) as $v) {
                    $v = trim($v);
                    if ($v !== '') {
                        $detail[] = ['value' => $v];
                    }
                }
            }
            $out[] = ['value' => $name, 'detail' => $detail];
        }
        return $out;
    }

    /** SKU detail 归一为字符串数组（兼容 JSON 数组 / 逗号串 / [{value}]） */
    private function adminNormalizeSkuDetail($value): array
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $v) {
                if (is_array($v)) {
                    $v = $v['value'] ?? '';
                }
                $v = is_scalar($v) ? trim((string)$v) : '';
                if ($v !== '') {
                    $out[] = $v;
                }
            }
            return $out;
        }
        $str = trim((string)$value);
        if ($str === '') {
            return [];
        }
        $decoded = json_decode($str, true);
        if (is_array($decoded)) {
            $out = [];
            foreach ($decoded as $v) {
                if (is_array($v)) {
                    $v = $v['value'] ?? '';
                }
                $v = is_scalar($v) ? trim((string)$v) : '';
                if ($v !== '') {
                    $out[] = $v;
                }
            }
            return $out;
        }
        $out = [];
        foreach (explode(',', $str) as $v) {
            $v = trim($v);
            if ($v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** 配送方式归一为 int 数组（兼容数组/逗号串） */
    private function adminNormalizeDeliveryWay($raw): array
    {
        if (is_array($raw)) {
            $arr = $raw;
        } else {
            $str = trim((string)$raw);
            $arr = $str === '' ? [] : explode(',', $str);
        }
        $out = [];
        foreach ($arr as $v) {
            if (!is_scalar($v)) {
                continue;
            }
            $v = trim((string)$v);
            if ($v === '' || !is_numeric($v)) {
                continue;
            }
            $n = (int)$v;
            if (!in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** 面议说明：数组/JSON/逗号串 → 字符串数组 */
    private function adminNormalizeNegotiableText($raw): array
    {
        if (is_array($raw)) {
            $arr = $raw;
        } else {
            $str = trim((string)$raw);
            if ($str === '') {
                return [];
            }
            $decoded = json_decode($str, true);
            $arr = is_array($decoded) ? $decoded : explode(',', $str);
        }
        $out = [];
        foreach ($arr as $v) {
            if (is_scalar($v)) {
                $v = trim((string)$v);
                if ($v !== '') {
                    $out[] = $v;
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** 图片列表归一（数组/JSON/逗号串 → 去空字符串数组，保序） */
    private function adminStringList($raw): array
    {
        if (is_array($raw)) {
            $arr = $raw;
        } else {
            $str = trim((string)$raw);
            if ($str === '') {
                $arr = [];
            } else {
                $decoded = json_decode($str, true);
                $arr = is_array($decoded) ? $decoded : explode(',', $str);
            }
        }
        $out = [];
        foreach ($arr as $v) {
            if (!is_scalar($v)) {
                continue;
            }
            $v = trim((string)$v);
            if ($v !== '' && !in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** 商品主图+轮播图列表解析（JSON 数组/逗号串） */
    private function adminParseSlider(array $product): array
    {
        $out = [];
        $push = function ($u) use (&$out) {
            $u = trim((string)$u);
            if ($u !== '' && !in_array($u, $out, true)) {
                $out[] = $u;
            }
        };
        $push($product['image'] ?? '');
        $slider = trim((string)($product['slider_image'] ?? ''));
        if ($slider !== '') {
            $decoded = json_decode($slider, true);
            $arr = is_array($decoded) ? $decoded : explode(',', $slider);
            foreach ($arr as $u) {
                if (is_string($u)) {
                    $push($u);
                }
            }
        }
        return $out;
    }

    /** labels JSON → 数组（保序） */
    private function adminDecodeLabels($labels): array
    {
        if (is_array($labels)) {
            return $labels;
        }
        $str = trim((string)$labels);
        if ($str === '') {
            return [];
        }
        $decoded = json_decode($str, true);
        return is_array($decoded) ? $decoded : [];
    }
}
