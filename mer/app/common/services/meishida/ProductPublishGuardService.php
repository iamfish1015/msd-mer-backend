<?php
// +----------------------------------------------------------------------
// | 每食达：商品可售 / 提交审核 闸门（P1a，2026-12-15）
// | 说明：
// |  - assertSaleable：可售条件（售价>0 + 主图 + ≥1 可见 SKU；2026-12-23 取消多档位价，档位覆盖校验已移除）
// |    供 P0 审核通过（scene=approve，文案与既有 P0 逐字一致）与 P1a 上架（scene=shelf）共用；
// |  - assertSubmittable：草稿提交审核的发布校验（名称/类目/售价/主图/SKU/
// |    预包装合规必填 2 项（保质期/储存温度）+进口单证/成本价）；平台侧提交不启用存量合规白名单；
// |    2026-12-20 老板拍板：产地/生产商改选填，合规必填=净含量/保质期/贮存条件（判据仍单点取 ProductSchemaService）；
// |    1.0.273：旧「最低批发价 min_price」不再作为提交拦截条件（UI 已删、按件数档位价为新口径；
// |    售价/档位价低于成本按负毛利转审核端红标 + 平台人工确认，不再在提交闸门直接拦）；
// |  - 只读校验，不写库；失败抛 ValidateException（业务 400）；
// |  - 质量缺项分组（core/compliance/conditional/sku/image）也在此统一，列表/详情/导出共用。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProductPublishGuardService
{
    public const SCENE_APPROVE = 'approve';
    public const SCENE_SHELF = 'shelf';

    /**
     * 可售/上架/通过文案（按场景）。
     * 注意：approve 场景文案与 P0 既有 ProductAuditGuardService 逐字一致（P0/SP 双入口共用），勿改。
     */
    public const SALEABLE_MESSAGES = [
        self::SCENE_APPROVE => [
            'price' => '售价必须大于 0，不能通过审核',
            'image' => '缺少主图，不能通过审核；请驳回并让商户补全后重新提交',
            'image_invalid' => '主图格式异常（当前不是有效的单张图片地址），不能通过审核；请驳回或修正后重新提交',
            'sku' => '商品未配置可售规格（SKU），不能通过审核；请驳回并让商户在小程序补全后重新提交',
        ],
        self::SCENE_SHELF => [
            'price' => '售价必须大于 0，不能上架',
            'image' => '缺少主图，不能上架',
            'image_invalid' => '主图格式异常（当前不是有效的单张图片地址），不能上架；请修正后重试',
            'sku' => '商品未配置可售规格（SKU），不能上架；请让商户在小程序补全后再提交审核',
        ],
    ];

    /** 质量缺项「核心」6 项（与列表 missing=core 口径一致；bar_code 取主表，其余取 ext） */
    public const CORE_MISSING_FIELDS = ['box_spec', 'net_content', 'bar_code', 'shelf_life', 'storage_temp', 'origin'];

    // ==================================================================
    // 图片列归一 / 主图有效性（P0-3）
    // 背景：商户端历史版本把 image/slider_image/规格图写成了 JSON 数组字符串（["https:\/\/..."]），
    //      C 端按单图 URL 使用会裂图、后台编辑校验报「图片地址格式错误」；写入口径统一为：
    //      image=单张 URL；slider_image=逗号分隔 URL；规格图=单张 URL。
    // ==================================================================

    /**
     * 解析图片列：兼容 数组 / JSON 数组字符串 / 逗号串 / 单张 URL；去空、保序、去重。
     * @param mixed $value
     * @return string[]
     */
    public static function parseImageList($value): array
    {
        $out = [];
        $push = function ($u) use (&$out) {
            if (is_string($u) || is_numeric($u)) {
                $u = trim((string)$u);
                if ($u !== '' && !in_array($u, $out, true)) {
                    $out[] = $u;
                }
            }
        };
        if (is_array($value)) {
            foreach ($value as $u) {
                $push($u);
            }
            return $out;
        }
        $raw = trim((string)$value);
        if ($raw === '' || strtolower($raw) === 'null') {
            return [];
        }
        if ($raw[0] === '[') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $u) {
                    $push($u);
                }
                return $out;
            }
        }
        foreach (explode(',', $raw) as $u) {
            $push(trim($u, " \t\n\r\0\x0B\"'[]"));
        }
        return $out;
    }

    /** 单图列归一：取第一张有效 URL（image / 规格图） */
    public static function normalizeImageValue($value): string
    {
        $list = self::parseImageList($value);
        return $list ? (string)$list[0] : '';
    }

    /** 多图列归一：逗号分隔（slider_image 历史/现有统一写法） */
    public static function normalizeImageCsv($value): string
    {
        return implode(',', self::parseImageList($value));
    }

    /** 是否为「单张图片地址」（C 端可直接渲染；排除 JSON 数组串/逗号串/引号/空白） */
    public static function isSingleImageUrl($value): bool
    {
        $raw = trim((string)$value);
        if ($raw === '') {
            return false;
        }
        if (preg_match('/[\s,"\'\[\]]/', $raw)) {
            return false;
        }
        return (bool)preg_match('#^(https?://|/)#i', $raw);
    }

    /**
     * 主图问题：null=正常；['kind'=>'empty'|'invalid','label'=>..,'detail'=>..]
     * - empty：主图为空（缺主图）
     * - invalid：主图存成了 JSON 数组串/逗号串/非 URL（历史数据脏值，C 端裂图）→ 同样不可通过/上架/提交
     */
    public static function primaryImageIssue(array $product): ?array
    {
        $raw = trim((string)($product['image'] ?? ''));
        if ($raw === '') {
            return ['kind' => 'empty', 'label' => '无主图', 'detail' => '商品主图为空'];
        }
        if (!self::isSingleImageUrl($raw)) {
            $first = self::normalizeImageValue($raw);
            return [
                'kind' => 'invalid',
                'label' => '主图异常',
                'detail' => $first !== '' ? '主图存成了多图/JSON 串，需修正为单张图片地址' : '主图不是有效的图片地址',
            ];
        }
        return null;
    }

    // ==================================================================
    // 可售 / 上架 / 审核通过 闸门
    // ==================================================================

    /**
     * 可售条件校验（售价>0 + 主图 + ≥1 可见 SKU + 成本价>0；2026-12-23 取消多档位价后不再校验档位覆盖）。
     * @param int    $productId
     * @param array  $product eb_store_product 行
     * @param string $scene   approve=审核通过（P0/SP）；shelf=平台上架（P1a）
     * @throws ValidateException
     */
    public static function assertSaleable(int $productId, array $product, string $scene = self::SCENE_SHELF, ?array $costOverride = null): void
    {
        if (!isset(self::SALEABLE_MESSAGES[$scene])) {
            $scene = self::SCENE_SHELF;
        }
        $msg = self::SALEABLE_MESSAGES[$scene];

        if ((float)($product['price'] ?? 0) <= 0) {
            throw new ValidateException($msg['price']);
        }
        $imgIssue = self::primaryImageIssue($product);
        if ($imgIssue !== null && $imgIssue['kind'] === 'empty') {
            throw new ValidateException($msg['image']);
        }
        if ($imgIssue !== null && $imgIssue['kind'] === 'invalid') {
            throw new ValidateException($msg['image_invalid']);
        }
        $uniques = self::visibleSkuUniques($productId);
        if (!$uniques) {
            throw new ValidateException($msg['sku']);
        }
        // 2026-12-23 取消多档位价：不再校验「每可见 SKU 档位价覆盖」（一个规格一个价）

        // 成本价（供货价/最低成本价）必填：每 SKU >0；否则分润毛利基数失真
        // 2026-12-20 P0：审核通过时若存在「待审的新供货价」，按新值判断（$costOverride），否则
        //   ①历史缺供货价的在售商品补录会被旧值 0 拦死；②把供货价改高到售价之上（负毛利）会被漏放行。
        self::assertCosts($productId, $product, $scene, $costOverride);
        // 2026-12-16 老板口径：低于成本（负毛利）不硬拦，改为「报警 + 平台人工审核」。
        // 通过场景由审核确认参数/日志控制（ProductAuditGuardService）；上架场景要求平台已有负毛利审核通过记录。
        if ($scene === self::SCENE_SHELF) {
            $neg = self::negativeProfitIssues($productId, $product, $costOverride);
            if ($neg['negative'] && !self::hasBelowCostApproval($productId, $neg)) {
                throw new ValidateException('商品存在负毛利（售价低于成本价），需平台审核通过后才能上架');
            }
        }
    }

    /**
     * 成本问题：missing=未填/<=0；high=成本>售价。按可见 SKU 逐条（SKU 无成本则回退商品级 cost 判断）。
     * @return array{missing: array, high: array}
     */
    public static function costIssues(int $productId, array $product = [], ?array $costOverride = null): array
    {
        $rows = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->where('is_show', 1)->field('sku,unique,price,cost')->select()->toArray();
        $ovSku = is_array($costOverride['sku'] ?? null) ? $costOverride['sku'] : [];
        $ovProduct = isset($costOverride['product']) && is_numeric($costOverride['product'])
            ? (float)$costOverride['product'] : null;
        $missing = [];
        $high = [];
        foreach ($rows as $row) {
            $sku = trim((string)($row['sku'] ?? ''));
            $label = $sku !== '' ? $sku : '默认规格';
            $cost = (float)($row['cost'] ?? 0);
            $unique = (string)($row['unique'] ?? '');
            // 待审新值按「SKU 展示串」对齐（'' = 单规格），unique 作兼容兜底
            if (isset($ovSku[(string)($row['sku'] ?? '')])) {
                $cost = (float)$ovSku[(string)($row['sku'] ?? '')];
            } elseif ($unique !== '' && isset($ovSku[$unique])) {
                $cost = (float)$ovSku[$unique];
            }
            $price = (float)($row['price'] ?? 0);
            if ($cost <= 0) {
                $missing[] = $label;
            } elseif ($price > 0 && $cost > $price) {
                $high[] = $label;
            }
        }
        if (!$rows) {
            $cost = $ovProduct !== null ? $ovProduct : (float)($product['cost'] ?? 0);
            if ($cost <= 0) $missing[] = '商品';
        }
        return ['missing' => array_values(array_unique($missing)), 'high' => array_values(array_unique($high))];
    }

    /**
     * 负毛利识别（2026-12-16 老板口径：低于 0 利润 → 报警 + 平台人工审核，而不是直接拒绝保存/提交）。
     * 口径（2026-12-23 取消多档位价后）：可见 SKU 成本>0 且 对外批发价 < 成本；商品级兜底。
     * @return array{negative: bool, items: array<int, array<string, mixed>>, missing_cost: array}
     */
    public static function negativeProfitIssues(int $productId, array $product = [], ?array $costOverride = null): array
    {
        $skus = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->where('is_show', 1)->field('sku,unique,price,cost')->select()->toArray();
        $ovSku = is_array($costOverride['sku'] ?? null) ? $costOverride['sku'] : [];
        $ovProduct = isset($costOverride['product']) && is_numeric($costOverride['product'])
            ? (float)$costOverride['product'] : null;
        $items = [];
        $missingCost = [];
        $productCost = $ovProduct !== null ? $ovProduct : (float)($product['cost'] ?? 0);
        if ($skus) {
            foreach ($skus as $row) {
                $unique = (string)($row['unique'] ?? '');
                $skuName = trim((string)($row['sku'] ?? ''));
                $label = $skuName !== '' ? $skuName : ($unique !== '' ? $unique : '默认规格');
                $cost = (float)($row['cost'] ?? 0);
                if (isset($ovSku[$skuName])) {
                    $cost = (float)$ovSku[$skuName];
                } elseif ($unique !== '' && isset($ovSku[$unique])) {
                    $cost = (float)$ovSku[$unique];
                }
                if ($cost <= 0) {
                    $cost = $productCost;
                }
                if ($cost <= 0) {
                    $missingCost[] = $label;
                    continue;
                }
                $skuPrice = (float)($row['price'] ?? 0);
                $priceBelow = $skuPrice > 0 && $skuPrice < $cost - 0.0001;
                if ($priceBelow) {
                    $items[] = [
                        'sku_unique' => $unique,
                        'sku' => $label,
                        'price' => $skuPrice,
                        'sale_price' => $skuPrice,
                        'cost' => $cost,
                        'price_below_cost' => true,
                        'tier_below_cost' => [],
                    ];
                }
            }
        } else {
            $price = (float)($product['price'] ?? 0);
            $cost = $productCost;
            if ($cost > 0 && $price > 0 && $price < $cost - 0.0001) {
                $items[] = [
                    'sku_unique' => '', 'sku' => '商品', 'price' => $price, 'sale_price' => $price,
                    'cost' => $cost, 'price_below_cost' => true, 'tier_below_cost' => [],
                ];
            }
        }
        return ['negative' => !empty($items), 'items' => $items, 'missing_cost' => array_values(array_unique($missingCost))];
    }

    /** 平台是否已对当前负毛利商品/价格留下「审核通过」记录（meishida_below_cost_log action=2） */
    public static function hasBelowCostApproval(int $productId, array $neg): bool
    {
        if (empty($neg['items'])) return true;
        foreach ($neg['items'] as $it) {
            $skuUnique = (string)($it['sku_unique'] ?? '');
            $approved = Db::name('meishida_below_cost_log')
                ->where('product_id', $productId)
                ->whereIn('sku_unique', [$skuUnique, ''])
                ->where('action', 2)
                ->where('sale_price', '>=', (float)($it['sale_price'] ?? 0) - 0.0001)
                ->order('log_id desc')->find();
            if (!$approved) return false;
        }
        return true;
    }

    /**
     * 平台人工确认负毛利通过：写入低于成本审批记录（供下单门禁 assertBelowCostApproved 与上架闸门识别）。
     * @return int 写入条数
     */
    public static function approveNegativeProfit(int $productId, array $product, int $adminId = 0, string $reason = ''): int
    {
        $neg = self::negativeProfitIssues($productId, $product);
        if (!$neg['negative']) return 0;
        $now = date('Y-m-d H:i:s');
        $merId = (int)($product['mer_id'] ?? 0);
        $rows = [];
        foreach ($neg['items'] as $it) {
            $exists = Db::name('meishida_below_cost_log')->where('product_id', $productId)
                ->where('sku_unique', (string)$it['sku_unique'])->where('action', 2)
                ->where('sale_price', '>=', (float)$it['sale_price'] - 0.0001)->find();
            if ($exists) continue;
            $rows[] = [
                'mer_id' => $merId,
                'product_id' => $productId,
                'sku_unique' => (string)$it['sku_unique'],
                'cost' => round((float)$it['cost'], 2),
                'sale_price' => round((float)$it['sale_price'], 2),
                'diff' => round((float)$it['sale_price'] - (float)$it['cost'], 2),
                'action' => 2,
                'operator_id' => $adminId,
                'operator_type' => 'platform',
                'reason' => $reason !== '' ? $reason : '负毛利平台人工审核通过（商品审核）',
                'confirm_items' => json_encode($it, JSON_UNESCAPED_UNICODE),
                'create_time' => $now,
            ];
        }
        if ($rows) Db::name('meishida_below_cost_log')->insertAll($rows);
        return count($rows);
    }

    /**
     * 成本价闸门（提交/审核通过/上架/商户提交共用）。
     * @param string $scene approve|shelf|merchant|submit
     */
    public static function assertCosts(int $productId, array $product = [], string $scene = self::SCENE_APPROVE, ?array $costOverride = null): void
    {
        $issues = self::costIssues($productId, $product, $costOverride);
        // 2026-12-16：成本>售价（负毛利）不再硬拦，改为审核端报警+平台人工确认；这里只拦「未填成本」。
        if (!$issues['missing']) return;
        $suffix = '未填成本价：' . implode('、', $issues['missing']);
        if ($scene === self::SCENE_APPROVE) {
            throw new ValidateException('商品成本价（供货价）不通过：' . $suffix . '；不能通过审核，请让品牌补全/核对后再提交');
        }
        if ($scene === self::SCENE_SHELF) {
            throw new ValidateException('商品成本价（供货价）不通过：' . $suffix . '；不能上架，请补全/核对后再试');
        }
        if ($scene === 'submit') {
            throw new ValidateException('成本价（供货价）未填（' . $suffix . '），不能提交审核；请为每个规格填写成本价（>0）');
        }
        throw new ValidateException('请为每个规格填写成本价（供货价）（' . $suffix . '）；成本价用于平台毛利/分润测算');
    }

    /**
     * 草稿提交审核的发布校验（与小程序 publish 同口径 + 红线；平台侧不启用存量合规白名单）。
     * 状态门槛（仅草稿可提交）由调用方校验。
     * @param int   $productId
     * @param array $product eb_store_product 行
     * @param array $ext     eb_meishida_product_ext 行（可为空数组）
     * @throws ValidateException
     */
    public static function assertSubmittable(int $productId, array $product, array $ext): void
    {
        // 1) 基础四项：名称 / 类目 / 售价 / 主图
        $missing = [];
        if (trim((string)($product['store_name'] ?? '')) === '') {
            $missing[] = '商品名称';
        }
        if ((int)($product['cate_id'] ?? 0) <= 0) {
            $missing[] = '商品分类';
        }
        if ((float)($product['price'] ?? 0) <= 0) {
            $missing[] = '售价';
        }
        $imgIssue = self::primaryImageIssue($product);
        if ($imgIssue !== null) {
            $missing[] = $imgIssue['kind'] === 'invalid' ? '主图（格式异常，请重新上传）' : '主图';
        }
        if ($missing) {
            throw new ValidateException('还有必填项未填：' . implode('、', $missing));
        }

        // 2) 可售规格（可见 SKU ≥ 1）
        $uniques = self::visibleSkuUniques($productId);
        if (!$uniques) {
            throw new ValidateException('商品未配置可售规格（SKU），不能提交审核；请让品牌方在小程序补全规格后再提交');
        }

        // 3) 2026-12-23 取消多档位价：不再校验档位价覆盖

        // 4) 预包装合规必填 2 项（保质期/储存温度）+ 条件项（进口单证）；平台提交不启用存量白名单
        //    2026-12-20 老板拍板：产地/生产商/SC/执行标准/包装图选填（包装图建议上传），不参与提交拦截
        $missingCompliance = self::missingComplianceNames($ext);
        if ($missingCompliance) {
            throw new ValidateException('预包装合规信息未填完整，不能提交审核：' . implode('、', $missingCompliance));
        }

        // 5) 成本价（供货价）必填；1.0.273：旧 min_price（最低批发价/最低销售价）不再作为提交拦截条件。
        //    背景：1.0.273 小程序已删「最低销售价/第二档加价」，不再写 min_price；旧值仍留在存量商品
        //    （生产仅 505=650/506=160/515=10 等少量），若继续校验会在商户改低 1 件价时被不可见旧值拦住。
        //    新口径：成本价必填 + 售价/档位价低于成本 → 负毛利红标 + 平台人工审核确认（见 assertSaleable /
        //    ProductAuditGuardService）；旧 PC 价格页属遗留，显式 min_price 的兼容校验保留在 P1b 编辑（见
        //    MerchantProductRepository::adminBuildEffective）。
        self::assertCosts($productId, $product, 'submit');
        // 2026-12-16：售价/档位价低于成本（负毛利）允许提交，转审核端红标 + 平台人工审核确认。
        // 1.0.273：不读取 min_price 拦截（旧隐藏值不再影响提交；显式兼容字段由 P1b 校验）。
    }

    // ==================================================================
    // 可售基础查询
    // ==================================================================

    /** 可见 SKU（is_show=1）的 unique 列表（去重，保序） */
    public static function visibleSkuUniques(int $productId): array
    {
        $rows = Db::name('store_product_attr_value')
            ->where('product_id', $productId)
            ->where('is_show', 1)
            ->column('unique');
        $out = [];
        foreach ($rows as $u) {
            $u = (string)$u;
            if (!isset($out[$u])) {
                $out[$u] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * SKU 覆盖统计（列表/详情/导出共用）。
     * sku_count = 可见 SKU 行数（store_product_attr_value.is_show=1，与发布/闸门口径一致）。
     * 2026-12-23 取消多档位价：不再统计档位覆盖，missing_tier 恒为 false（保留字段以兼容列表筛选契约）。
     * @return array{sku_count:int,tier_covered:int,missing_tier:bool}
     */

    public static function skuStats(int $productId, array $product): array
    {
        $rows = Db::name('store_product_attr_value')
            ->where('product_id', $productId)
            ->where('is_show', 1)
            ->column('unique');
        $skuCount = count($rows);
        // 2026-12-23 取消多档位价：不再统计档位覆盖（missing_tier 恒 false）
        return ['sku_count' => $skuCount, 'tier_covered' => $skuCount, 'missing_tier' => false];
    }

    // ==================================================================
    // 合规 / 缺项 / 质量分组（列表、详情、导出共用同一口径）
    // ==================================================================

    /**
     * 预包装合规 + 条件必填 所用字段值（取自 ext；is_import 归一为 0/1）。
     * 1.0.273 5+2：外部 key `storage` ← ext.storage_temp；`exec_standard` ← ext.exec_standard；
     * SC/执行标准/包装图为选填，仅回传供审核参考/预检，不参与必填缺项。
     */
    public static function complianceValues(array $ext): array
    {
        $isImport = (int)($ext['is_import'] ?? 0) === 1 ? 1 : 0;
        return [
            'net_content' => $ext['net_content'] ?? '',
            'shelf_life' => $ext['shelf_life'] ?? '',
            'storage' => $ext['storage_temp'] ?? '',
            'origin' => $ext['origin'] ?? '',
            'producer' => $ext['producer'] ?? '',
            'license_no' => $ext['license_no'] ?? '',
            'exec_standard' => trim((string)($ext['exec_standard'] ?? '')) !== '' ? $ext['exec_standard'] : ($ext['standard_no'] ?? ''),
            'standard_no' => $ext['standard_no'] ?? '',
            'packaging_image' => $ext['packaging_image'] ?? '',
            'box_spec' => $ext['box_spec'] ?? '',
            'is_import' => $isImport,
            'import_docs' => $ext['import_docs'] ?? '',
        ];
    }

    /**
     * 合规缺项分组：compliance=合规必填 2 项（保质期/储存温度）；legacyFour=true 时只留保质期（旧 1.0.272 兼容）；
     * conditional=条件必填（如进口单证）。
     * 2026-12-23：包装图/净含量/产地/生产商/SC（license_no）/执行标准（exec_standard，含产品标准证号 standard_no）/品种/品牌/箱规为选填，不进入本分组。
     * @return array{compliance:string[],conditional:string[]}
     */
    public static function missingComplianceGroups(array $ext, bool $legacyFour = false): array
    {
        /** @var ProductSchemaService $schema */
        $schema = app()->make(ProductSchemaService::class);
        $values = self::complianceValues($ext);
        $required = $legacyFour ? $schema->legacyRequiredComplianceFields() : $schema->requiredComplianceFields();
        $out = ['compliance' => [], 'conditional' => []];
        foreach ($required as $k) {
            if (self::isEmptyValue($values[$k] ?? null)) {
                $out['compliance'][] = $k;
            }
        }
        foreach ($schema->conditionalRequiredFields($values) as $k) {
            if (self::isEmptyValue($values[$k] ?? null)) {
                $out['conditional'][] = $k;
            }
        }
        return $out;
    }

    /** 合规缺项 key（合规必填 2 项/兼容旧端仅保质期 + 条件项并集） */
    public static function missingComplianceKeys(array $ext, bool $legacyFour = false): array
    {
        $groups = self::missingComplianceGroups($ext, $legacyFour);
        return array_values(array_unique(array_merge($groups['compliance'], $groups['conditional'])));
    }

    /** 合规缺项中文名（与小程序 publish 提示一致，来自 product_schema 字段名） */
    public static function missingComplianceNames(array $ext, bool $legacyFour = false): array
    {
        /** @var ProductSchemaService $schema */
        $schema = app()->make(ProductSchemaService::class);
        $values = self::complianceValues($ext);
        $required = $legacyFour ? $schema->legacyRequiredComplianceFields() : $schema->requiredComplianceFields();
        $keys = array_merge(
            $required,
            $schema->conditionalRequiredFields($values)
        );
        $names = [];
        foreach (array_values(array_unique($keys)) as $k) {
            if (self::isEmptyValue($values[$k] ?? null)) {
                $names[] = $schema->fieldName($k);
            }
        }
        return $names;
    }

    /** 核心缺项 key（箱规/净含量/69码/保质期/储存/产地；bar_code 取主表，其余取 ext） */
    public static function missingCoreKeys(array $product, array $ext): array
    {
        $out = [];
        foreach (self::CORE_MISSING_FIELDS as $k) {
            $v = ($k === 'bar_code') ? ($product['bar_code'] ?? '') : ($ext[$k] ?? '');
            if (self::isEmptyValue($v)) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /**
     * 质量缺项分组（详情/列表/导出统一口径）。
     * @return array{core:string[],compliance:string[],conditional:string[],sku:string[],tier:string[],image:string[]}
     */
    public static function missingQualityGroups(array $product, array $ext, int $skuCount, bool $missingTier): array
    {
        $complianceGroups = self::missingComplianceGroups($ext);
        return [
            'core' => self::missingCoreKeys($product, $ext),
            'compliance' => $complianceGroups['compliance'],
            'conditional' => $complianceGroups['conditional'],
            'sku' => $skuCount <= 0 ? ['sku'] : [],
            'tier' => $missingTier ? ['tier'] : [],
            'image' => self::primaryImageIssue($product) !== null ? ['image'] : [],
        ];
    }

    /** 质量缺项分组拍平（保持 core → compliance → conditional → sku → tier → image 顺序并去重） */
    public static function flattenQualityMissing(array $groups): array
    {
        $out = [];
        foreach (['core', 'compliance', 'conditional', 'sku', 'tier', 'image'] as $g) {
            foreach ((array)($groups[$g] ?? []) as $k) {
                $out[$k] = true;
            }
        }
        return array_keys($out);
    }

    /** 空值判定（null / 空串；数组全空视为空） */
    public static function isEmptyValue($v): bool
    {
        if (is_array($v)) {
            foreach ($v as $item) {
                if (trim((string)$item) !== '') {
                    return false;
                }
            }
            return true;
        }
        return $v === null || trim((string)$v) === '';
    }
}
