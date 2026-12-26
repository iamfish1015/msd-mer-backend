<?php
// +----------------------------------------------------------------------
// | 每食达：平台「商品代录 / 完整编辑」服务（P1b-2a，2026-12-15）
// | 职责：
// |  - GET manage/schema：表单 schema（分类双轨 cate_tree/cate_v3/cate_map、属性模板、
// |    合规字段/选项/限制、启用商户下拉、默认值、审核开关、caps）；
// |  - POST manage/create：代录新建（草稿/提交审核；审核开关/超管 auto_approve）；
// |  - POST manage/update：平台编辑（mode=restricted|full；不触发复审、不自动下架；
// |    submit=1 仅草稿/已驳回可提交）；
// |  - 写后副作用：sima_log（manage_create/manage_update/manage_submit/manage_force_approve）
// |    + msd_operation_log（module=product_manage）+ 通知商户（v2→旧链兜底）+ SPU/缓存；
// |  - 分类映射/属性模板/商户下拉等目录查询（static，供 detail 扩展复用）。
// | 写入核心在 MerchantProductRepository::adminCreate/adminUpdate（复用小程序正路）；
// | 本服务只做参数/权限 opts/日志/通知/响应编排。
// | 约束：不新增表/不改结构；不打印凭据/PII；日志/通知失败不阻断主流程。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\MerchantNoticeRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\OperationLogRepository;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class ProductAgentService
{
    const CUSTOMER_TYPES = ['wholesale', 'chain', 'restaurant', 'canteen'];
    const CUSTOMER_TYPE_TEXT = [
        'wholesale' => '二批',
        'chain' => '餐饮连锁',
        'restaurant' => '餐饮门店',
        'canteen' => '政企校食堂',
    ];
    /**
     * 1.0.274 销售单位（P1）：常用单位选项（保留旧 6 项并补齐小程序自定义规格可自动取到的单位）。
     * 仅作管理端下拉/文档展示；校验已放宽为 1–8 字安全规则（见 schema unit_name allow_custom 与
     * MerchantProductRepository::isValidUnitName），自定义单位可直接输入，不再限枚举。
     */
    const UNIT_OPTIONS = ['件', '箱', '组', '袋', '包', '条', '盒', '个', '枚', '提', '把', '瓶', '桶', '听', '罐', '斤', 'kg', 'ml', 'g', 'L', '升'];
    const STORAGE_TEMP_OPTIONS = ['-18℃冷冻', '-25℃冷冻', '冷藏 0-4℃', '冰鲜', '常温'];
    const DELIVERY_WAY_OPTIONS = [
        ['value' => 3, 'label' => '同城配送'],
    ];
    const GROUPS = [
        'basic' => '基础信息',
        'spec' => '规格与价格',
        'compliance' => '合规与仓储',
        'attr' => '类目属性',
        'detail' => '商品详情',
    ];
    const LIMITS = [
        'store_name' => 60,
        'store_info' => 120,
        'keyword' => 60,
        'unit_name' => 8,
        'image_main' => 3,
        'image_detail' => 9,
        'image_shot' => 3,
        'main_image_url' => 128,
        'sku_image_url' => 128,
        'slider_total_chars' => 2000,
        'content_text' => 2000,
        'tier_types' => 4,
        'tier_max_qty_levels' => 3,
        'tier_min_discount' => 0.15,
        'sku_max' => 50,
        'spec_value_len' => 30,
        'price_max' => 999999.99,
        'stock_max' => 99999999,
        'bar_code_len' => 13,
        'packaging_image' => 500,
        'import_docs' => 500,
    ];
    const DEFAULT_OFFLINE_LINK = '/pages/meishida-merchant/merchant-products';
    const EDIT_LINK = '/pages/meishida-merchant/merchant-product-edit?id=';

    // ==================================================================
    // schema（GET manage/schema）
    // ==================================================================

    /**
     * 表单 schema（契约 §6.1）。
     * @param array $raw  query: cate_id? / product_id? / mer_id?
     * @param array $caps controller 计算的权限位
     * @return array
     */
    public function schemaData(array $raw, array $caps = []): array
    {
        $productId = (int)($raw['product_id'] ?? 0);
        $cateId = (int)($raw['cate_id'] ?? 0);
        $merId = (int)($raw['mer_id'] ?? 0);

        $savedAttrs = [];
        $isImport = 0;
        $storedCateId = 0;
        $storedMerId = 0;
        if ($productId > 0) {
            $p = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)
                ->field('product_id,mer_id,cate_id,cate_code')->find();
            if (!$p) {
                throw new ValidateException('商品不存在');
            }
            $storedCateId = (int)$p['cate_id'];
            $storedMerId = (int)$p['mer_id'];
            if ($cateId <= 0) {
                $cateId = $storedCateId;
            }
            if ($merId <= 0) {
                $merId = $storedMerId;
            }
            $ext = Db::name('meishida_product_ext')->where('product_id', $productId)->find() ?: [];
            $isImport = (int)($ext['is_import'] ?? 0) === 1 ? 1 : 0;
            $savedAttrs = self::savedAttrValues($productId);
        }

        // 分类：cate_id 非法 → 400
        $attrTpl = ['list' => [], 'saved' => $savedAttrs];
        if ($cateId > 0) {
            $cateRow = self::platformCategoryRow($cateId);
            if (!$cateRow) {
                throw new ValidateException('平台分类不存在');
            }
            $attrTpl = self::attrTplFor($cateId, $productId, ['is_import' => $isImport]);
            $attrTpl['saved'] = $savedAttrs;
        }

        // 商户：仅启用且未删除；非法 → 400
        $merchant = null;
        $defaults = self::baseDefaults();
        if ($merId > 0) {
            $merchant = self::merchantRow($merId);
            if (!$merchant || (int)$merchant['is_del'] === 1 || (int)$merchant['status'] !== 1 || (int)$merchant['mer_state'] !== 1) {
                throw new ValidateException('品牌不存在或已停用');
            }
            $defaults = array_merge($defaults, self::merchantDefaults($merId));
            $merchant = [
                'mer_id' => (int)$merchant['mer_id'],
                'mer_name' => (string)$merchant['mer_name'],
                'status' => (int)$merchant['status'],
                'mer_state' => (int)$merchant['mer_state'],
                'delivery_way' => $defaults['delivery_way'],
                'delivery_free' => 1,
            ];
        }

        return [
            'fields' => self::fieldDefs(),
            'groups' => self::GROUPS,
            'options' => [
                'unit_name' => self::UNIT_OPTIONS,
                'storage_temp' => self::STORAGE_TEMP_OPTIONS,
                'spec_type' => [
                    ['value' => 0, 'label' => '单规格'],
                    ['value' => 1, 'label' => '多规格'],
                ],
                'customer_types' => self::customerTypeOptions(),
                'delivery_way' => self::DELIVERY_WAY_OPTIONS,
            ],
            'limits' => self::LIMITS,
            'cate_tree' => self::cateTree(),
            'cate_v3' => self::cateV3List(),
            'cate_map' => self::cateMap(),
            'cate_map_options' => self::cateMapOptions(),
            'cate_leaves' => self::cateLeaves(),
            'attr_tpl' => $attrTpl,
            'merchants' => self::enabledMerchants(),
            'merchant' => $merchant,
            'defaults' => $defaults,
            // 2026-12-20 配送方式（老板 1+2+3）：平台代录新建的勾选默认值 = 按商户同城履约能力
            //   has=1 → defaults.delivery_way=[1,3]；has=0 → [1,2]。前端不需要自己猜商户类型。
            'local_delivery' => [
                'has'          => $merId > 0 && MerchantLocalDeliveryService::hasLocalCapability($merId) ? 1 : 0,
                'default_ways' => $merId > 0 ? MerchantLocalDeliveryService::defaultWays($merId) : self::baseDefaults()['delivery_way'],
                'options'      => MerchantLocalDeliveryService::options(),
            ],
            'audit_enabled' => ProductAuditConfig::required(),
            'caps' => [
                'create' => !empty($caps['create']),
                'update' => !empty($caps['update']),
                'upload' => !empty($caps['upload']),
                'schema' => true,
                'ai' => false,
            ],
            'customer_types' => self::customerTypeOptions(),
        ];
    }

    // ==================================================================
    // create / update
    // ==================================================================

    /**
     * 代录新建（POST manage/create）。
     * @param array $raw   请求体（JSON）
     * @param array $admin ['admin_id','account','level']
     * @return array{message:string,data:array}
     */
    public function create(array $raw, array $admin): array
    {
        $adminId = (int)($admin['admin_id'] ?? 0);
        $account = (string)($admin['account'] ?? '');
        $isSuper = (int)($admin['level'] ?? 1) === 0;
        $submit = self::flag($raw, 'submit') ? 1 : 0;
        $opts = $this->parseOpts($raw, $isSuper, $submit);
        $merId = (int)($raw['mer_id'] ?? 0);
        if ($merId <= 0 && isset($raw['product']['mer_id'])) {
            $merId = (int)$raw['product']['mer_id'];
        }
        if ($merId <= 0) {
            throw new ValidateException('请选择有效的归属品牌（仅启用且未删除品牌）');
        }
        $payload = $this->extractPayload($raw);
        /** @var MerchantProductRepository $repo */
        $repo = app()->make(MerchantProductRepository::class);
        $res = $repo->adminCreate($adminId, $account, $merId, $payload, $submit, $opts);

        $this->afterWrite('create', $res, $admin, $opts, $submit, 'full');

        $message = '已保存草稿';
        if ($submit === 1) {
            if (!empty($res['auto_approve_forced'])) {
                $message = '已上架（平台代录强制通过）';
            } elseif (!empty($res['auto_approved'])) {
                $message = '已上架（当前免审核）';
            } else {
                $message = '已提交审核';
            }
        }
        return [
            'message' => $message,
            'data' => $this->shapeData($res, $adminId, false),
        ];
    }

    /**
     * 平台编辑（POST manage/update）。
     * @return array{message:string,data:array}
     */
    public function update(array $raw, array $admin): array
    {
        $adminId = (int)($admin['admin_id'] ?? 0);
        $account = (string)($admin['account'] ?? '');
        $isSuper = (int)($admin['level'] ?? 1) === 0;
        $productId = (int)($raw['product_id'] ?? 0);
        if ($productId <= 0) {
            throw new ValidateException('参数错误');
        }
        $mode = trim((string)($raw['mode'] ?? 'full'));
        if ($mode === '') {
            $mode = 'full';
        }
        if (!in_array($mode, ['restricted', 'full'], true)) {
            throw new ValidateException('参数错误');
        }
        $submit = self::flag($raw, 'submit') ? 1 : 0;
        $opts = $this->parseOpts($raw, $isSuper, $submit);
        $payload = $this->extractPayload($raw);
        if (array_key_exists('mer_id', $raw) && $raw['mer_id'] !== null && $raw['mer_id'] !== '') {
            $payload['mer_id'] = $raw['mer_id'];
        } elseif (isset($raw['product']['mer_id']) && (int)$raw['product']['mer_id'] > 0) {
            // 兼容 FE 把归属商户放在 product.mer_id：交给 repo 做「不可修改归属」校验
            $payload['mer_id'] = (int)$raw['product']['mer_id'];
        }
        /** @var MerchantProductRepository $repo */
        $repo = app()->make(MerchantProductRepository::class);
        $res = $repo->adminUpdate($adminId, $account, $productId, $payload, $submit, $mode, $opts);

        $this->afterWrite('update', $res, $admin, $opts, $submit, $mode);

        $beforeStatus = (int)($res['before_audit_status'] ?? 0);
        $beforeShow = (int)($res['before_is_show'] ?? 0);
        $message = '已保存';
        if ($submit === 1) {
            if (!empty($res['auto_approve_forced'])) {
                $message = '已上架（平台代录强制通过）';
            } elseif (!empty($res['auto_approved'])) {
                $message = '已上架（当前免审核）';
            } else {
                $message = '已保存并提交审核';
            }
        } elseif ($beforeShow === 1 && $beforeStatus === 3 && (int)$res['is_show'] === 1) {
            $message = '已保存（商品仍在售，未重新审核）';
        }
        return [
            'message' => $message,
            'data' => $this->shapeData($res, $adminId, true),
        ];
    }

    /** 代录/编辑响应 data（create/update 共用；update 追加 diff/mode/before_*） */
    private function shapeData(array $res, int $adminId, bool $isUpdate): array
    {
        $agent = ['admin_id' => $adminId, 'admin_name' => self::adminName($adminId)];
        $data = [
            'product_id' => (int)$res['product_id'],
            'mer_id' => (int)$res['mer_id'],
            'audit_status' => (int)$res['audit_status'],
            'is_show' => (int)$res['is_show'],
            'submitted' => (bool)$res['submitted'],
            'auto_approved' => (bool)$res['auto_approved'],
            'auto_approve_forced' => (bool)($res['auto_approve_forced'] ?? false),
            'audit_enabled' => (bool)($res['audit_enabled'] ?? true),
            'warnings' => array_values((array)($res['warnings'] ?? [])),
            'agent' => $agent,
        ];
        if ($isUpdate) {
            $data['mode'] = (string)($res['mode'] ?? 'full');
            $data['before_audit_status'] = $res['before_audit_status'] ?? null;
            $data['before_is_show'] = (int)($res['before_is_show'] ?? 0);
            $data['diff_fields'] = array_values((array)($res['diff_fields'] ?? []));
            $data['changed_fields'] = array_values((array)($res['changed_fields'] ?? []));
        } else {
            $data['changed_fields'] = array_values((array)($res['changed_fields'] ?? []));
        }
        return $data;
    }

    /**
     * 写后副作用：sima_log + msd_operation_log + 通知（v2 事件→旧链兜底）。
     * 失败不阻断（全部 try/catch；通知失败只记日志）。
     */
    private function afterWrite(string $op, array $res, array $admin, array $opts, int $submit, string $mode): void
    {
        $adminId = (int)($admin['admin_id'] ?? 0);
        $account = (string)($admin['account'] ?? '');
        $pid = (int)$res['product_id'];
        $merId = (int)$res['mer_id'];
        $storeName = (string)($res['product_name'] ?? '');
        $now = (string)($res['now'] ?? date('Y-m-d H:i:s'));
        $auto = !empty($res['auto_approved']);
        $forced = !empty($res['auto_approve_forced']);
        $auditEnabled = !empty($res['audit_enabled']);
        /** @var ProductManageService $mgr */
        $mgr = app()->make(ProductManageService::class);

        // 1) sima_log：manage_create / manage_update (+ manage_submit / manage_force_approve)
        $base = [
            'source' => 'mer_admin_agent',
            'mer_id' => $merId,
            'admin_id' => $adminId,
            'mode' => $mode,
            'submit' => $submit,
            'auto_approve' => $forced ? 1 : 0,
            'force_price' => !empty($opts['force_price']) ? 1 : 0,
            'force_tier' => !empty($opts['force_tier']) ? 1 : 0,
            'fields' => array_values((array)($res['changed_fields'] ?? [])),
            'diff' => (array)($res['diff'] ?? []),
            'warnings' => array_values((array)($res['warnings'] ?? [])),
            'audit_status' => (int)$res['audit_status'],
            'is_show' => (int)$res['is_show'],
            'audit_enabled' => $auditEnabled,
            'product_name' => mb_substr($storeName, 0, 80),
        ];
        $mgr->logAction($adminId, $op === 'create' ? 'manage_create' : 'manage_update', $pid, $base);
        if ($submit === 1) {
            $mgr->logAction($adminId, 'manage_submit', $pid, array_merge($base, [
                'auto_approved' => $auto ? 1 : 0,
                'auto_approve_forced' => $forced ? 1 : 0,
                'audit_enabled' => $auditEnabled,
            ]));
        }
        if ($forced) {
            $mgr->logAction($adminId, 'manage_force_approve', $pid, array_merge($base, [
                'source' => 'mer_admin_agent',
                'reason' => '超管代录强制通过（audit 开关=' . ($auditEnabled ? '1' : '0') . '）',
            ]));
        }

        // 2) msd_operation_log（module=product_manage；失败不阻断，仓库内部已吞异常）
        try {
            /** @var OperationLogRepository $oplog */
            $oplog = app()->make(OperationLogRepository::class);
            $verb = $op === 'create' ? '代录商品' : '平台编辑';
            $stateText = $submit === 1
                ? ($forced ? '强制通过上架' : ($auto ? '免审核自动上架' : '提交审核'))
                : '草稿/保存';
            $remark = $verb . '：商户 #' . $merId . ' ' . mb_substr($storeName, 0, 60) . '（商品 #' . $pid . '，' . $stateText . '）';
            $after = [
                'product_id' => $pid,
                'mer_id' => $merId,
                'submit' => $submit,
                'mode' => $mode,
                'audit_status' => (int)$res['audit_status'],
                'is_show' => (int)$res['is_show'],
                'audit_enabled' => $auditEnabled,
                'created_by' => $adminId,
                'auto_approved' => $auto ? 1 : 0,
                'auto_approve_forced' => $forced ? 1 : 0,
                'diff_fields' => array_values((array)($res['diff_fields'] ?? [])),
            ];
            $oplog->record($adminId, $account, 'product_manage', $op, $pid, $remark, $after);
            if ($submit === 1) {
                $subRemark = ($op === 'create' ? '代录' : '编辑') . '后提交审核：商户 #' . $merId . ' '
                    . mb_substr($storeName, 0, 60) . '（商品 #' . $pid . '，' . ($auto ? ($forced ? '强制通过上架' : '免审核自动上架') : '待审') . '）';
                $oplog->record($adminId, $account, 'product_manage', 'submit', $pid, $subRemark, $after);
            }
        } catch (\Throwable $e) {
            Log::warning('agent product oplog fail pid=' . $pid . ': ' . $e->getMessage());
        }

        // 3) 通知：仅提交/自动通过；草稿/纯保存不通知
        if ($submit === 1) {
            $pRow = Db::name('store_product')->where('product_id', $pid)
                ->field('product_id,mer_id,store_name')->find() ?: [];
            if ($auto) {
                $this->notifyApprovedAgent($pRow, $adminId, $now, $forced);
            } else {
                $this->notifySubmittedAgent($pRow, $adminId, $now);
            }
        }
    }

    /**
     * 提交审核通知：product.submitted；v2 未接管 → 旧链站内信（每个商户管理员 1 条）。
     * @return bool v2 是否接管
     */
    private function notifySubmittedAgent(array $product, int $adminId, string $now): bool
    {
        $pid = (int)($product['product_id'] ?? 0);
        $merId = (int)($product['mer_id'] ?? 0);
        $name = (string)($product['store_name'] ?? '');
        $handled = false;
        try {
            $handled = NoticeDispatchService::fire('product.submitted', [
                'product_id' => $pid,
                'mer_id' => $merId,
                'product_name' => $name,
                'submit_time' => $now,
                'actor_admin_id' => $adminId,
                'allow_self' => false,
            ]);
        } catch (\Throwable $e) {
            Log::warning('notify v2 product.submitted(agent) fail pid=' . $pid . ': ' . $e->getMessage());
        }
        if (!$handled) {
            try {
                $uids = Db::name('meishida_merchant_staff')
                    ->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)->column('uid');
                if ($uids) {
                    /** @var MerchantNoticeRepository $notice */
                    $notice = app()->make(MerchantNoticeRepository::class);
                    $title = '商品已提交审核';
                    $content = '平台已为您提交商品《' . $name . '》审核，审核通过后将自动上架；如需修改请联系平台运营。';
                    $link = self::EDIT_LINK . $pid;
                    foreach ($uids as $uid) {
                        $notice->push((int)$uid, $merId, 'product', $title, $content, $link);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('agent product submitted notice fail pid=' . $pid . ': ' . $e->getMessage());
            }
        }
        return $handled;
    }

    /**
     * 审核通过/自动上架通知：product.approved；v2 未接管 → 旧链站内信兜底。
     * @return bool v2 是否接管
     */
    private function notifyApprovedAgent(array $product, int $adminId, string $now, bool $forced = false): bool
    {
        $pid = (int)($product['product_id'] ?? 0);
        $merId = (int)($product['mer_id'] ?? 0);
        $name = (string)($product['store_name'] ?? '');
        $resultText = $forced ? '已通过并上架（平台代录强制通过）' : '已通过并上架（当前免审核）';
        $handled = false;
        try {
            $handled = NoticeDispatchService::fire('product.approved', [
                'product_id' => $pid,
                'mer_id' => $merId,
                'product_name' => $name,
                'reason' => '',
                'result' => $resultText,
                'audit_time' => $now,
                'actor_admin_id' => $adminId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('notify v2 product.approved(agent) fail pid=' . $pid . ': ' . $e->getMessage());
        }
        if (!$handled) {
            try {
                $uids = Db::name('meishida_merchant_staff')
                    ->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)->column('uid');
                if ($uids) {
                    /** @var MerchantNoticeRepository $notice */
                    $notice = app()->make(MerchantNoticeRepository::class);
                    $title = '商品审核通过';
                    $content = $forced
                        ? '《' . $name . '》已由平台代录强制通过并上架，可正常展示与交易。'
                        : '《' . $name . '》已通过平台审核并上架，可正常展示与交易。';
                    $link = self::EDIT_LINK . $pid;
                    foreach ($uids as $uid) {
                        $notice->push((int)$uid, $merId, 'product', $title, $content, $link);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('agent product approved notice fail pid=' . $pid . ': ' . $e->getMessage());
            }
        }
        return $handled;
    }

    // ==================================================================
    // 参数/权限 opts
    // ==================================================================

    /** 提取写请求中的 payload 顶层键（只取白名单，避免把无关字段透传） */
    private function extractPayload(array $raw): array
    {
        $out = [];
        $productKeys = [
            'store_name', 'store_info', 'keyword', 'unit_name', 'cate_id', 'cate_code', 'spec_type',
            'delivery_way', 'delivery_free', 'temp_id', 'pay_limit', 'once_min_count', 'once_max_count',
            'is_price_negotiable', 'price_negotiable_text', 'min_price', 'once_min_count',
            'images_main', 'images_detail', 'images_shot', 'video_link', 'video_cover', 'content_text',
            'product_params', 'frozen_attrs', 'compliance', 'attrs', 'bar_code',
            // 1.0.274 P2：可编辑自定义规格标记（管理端接口可选透传；不传时后端保留旧标记∩当前规格值）
            'custom_specs',
            // 兼容：合规/冻品字段误放 product 顶层（服务端会合并）
            'net_content', 'origin', 'is_import', 'import_docs', 'producer', 'license_no', 'packaging_image',
            'variety', 'brand_name', 'standard_no', 'shelf_life', 'storage_temp', 'storage', 'exec_standard', 'glaze_rate', 'box_spec',
        ];
        if (isset($raw['product']) && is_array($raw['product'])) {
            $out['product'] = [];
            foreach ($productKeys as $k) {
                if (array_key_exists($k, $raw['product'])) {
                    $out['product'][$k] = $raw['product'][$k];
                }
            }
        }
        foreach (['attr', 'attrValue', 'tiers'] as $k) {
            if (array_key_exists($k, $raw) && is_array($raw[$k])) {
                $out[$k] = $raw[$k];
            }
        }
        return $out;
    }

    /**
     * 解析并校验 force_price/force_tier/auto_approve（仅超管可用）。
     * 非超管显式传 1 → 400（不静默忽略，便于审计/测试）。
     * @return array{force_price:bool,force_tier:bool,auto_approve:bool}
     */
    private function parseOpts(array $raw, bool $isSuper, int $submit): array
    {
        $forcePrice = self::flag($raw, 'force_price');
        $forceTier = self::flag($raw, 'force_tier');
        $autoApprove = self::flag($raw, 'auto_approve');
        if (($forcePrice || $forceTier || $autoApprove) && !$isSuper) {
            throw new ValidateException('仅超级管理员可使用强制通过/放宽校验参数');
        }
        if ($autoApprove && $submit !== 1) {
            throw new ValidateException('平台代录强制通过仅支持提交审核（submit=1）');
        }
        return [
            'force_price' => $forcePrice,
            'force_tier' => $forceTier,
            'auto_approve' => $autoApprove,
        ];
    }

    /** 0/1 标志解析（兼容 bool / "1" / "true"） */
    private static function flag(array $raw, string $key): bool
    {
        if (!array_key_exists($key, $raw)) {
            return false;
        }
        $v = $raw[$key];
        if (is_bool($v)) {
            return $v;
        }
        if (is_scalar($v)) {
            $s = strtolower(trim((string)$v));
            return in_array($s, ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    // ==================================================================
    // 目录/静态查询（schema、detail、repo 共用；每次查询小表，不做跨请求静态缓存）
    // ==================================================================

    /** 启用的平台旧分类（mer_id=0, is_show=1） */
    public static function platformCategories(): array
    {
        try {
            return Db::name('store_category')->where('mer_id', 0)->where('is_show', 1)
                ->order('sort asc, store_category_id asc')
                ->field('store_category_id,pid,cate_name,sort,level')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 单个启用平台旧分类 */
    public static function platformCategoryRow(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $row = Db::name('store_category')->where('store_category_id', $id)
                ->where('mer_id', 0)->where('is_show', 1)->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 旧分类树（递归 3 层：一级 → 二级 → 三级叶子；children=[] 表示可选叶子） */
    public static function cateTree(): array
    {
        $rows = self::platformCategories();
        $byPid = [];
        foreach ($rows as $r) {
            $byPid[(int)$r['pid']][] = $r;
        }
        $build = function (int $pid, int $depth) use (&$build, $byPid): array {
            $out = [];
            foreach (($byPid[$pid] ?? []) as $r) {
                $id = (int)$r['store_category_id'];
                $children = $depth < 5 ? $build($id, $depth + 1) : [];
                $out[] = [
                    'store_category_id' => $id,
                    'cate_id' => $id,
                    'cate_name' => (string)$r['cate_name'],
                    'pid' => (int)$r['pid'],
                    'level' => (int)$r['level'],
                    'children' => $children,
                ];
            }
            return $out;
        };
        return $build(0, 1);
    }

    /** 叶子旧分类平铺（children=[] 的节点；cate_id 可直接回填） */
    public static function cateLeaves(): array
    {
        $rows = self::platformCategories();
        $hasChild = [];
        $byId = [];
        foreach ($rows as $r) {
            $id = (int)$r['store_category_id'];
            $pid = (int)$r['pid'];
            $byId[$id] = $r;
            if ($pid > 0) {
                $hasChild[$pid] = true;
            }
        }
        $all = config('attr_templates');
        if (!is_array($all)) {
            $all = [];
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['store_category_id'];
            if (isset($hasChild[$id])) {
                continue;
            }
            $parent = $byId[(int)$r['pid']] ?? null;
            $top = $parent ? ($byId[(int)$parent['pid']] ?? null) : null;
            $path = [];
            if ($top) {
                $path[] = (string)$top['cate_name'];
            }
            if ($parent) {
                $path[] = (string)$parent['cate_name'];
            }
            $path[] = (string)$r['cate_name'];
            $tplHit = isset($all[(string)$r['cate_name']]) || ($parent && isset($all[(string)$parent['cate_name']]));
            $out[] = [
                'cate_id' => $id,
                'cate_name' => (string)$r['cate_name'],
                'parent_name' => $parent ? (string)$parent['cate_name'] : '',
                'top_name' => $top ? (string)$top['cate_name'] : ($parent ? (string)$parent['cate_name'] : ''),
                'path_names' => $path,
                'has_attr_tpl' => (bool)$tplHit,
            ];
        }
        return $out;
    }

    /** v3 启用二级分类（msd_cate_def tier=2 status=1） */
    public static function cateV3List(): array
    {
        try {
            $rows = Db::table('msd_cate_def')->where('tier', 2)->where('status', 1)
                ->order('sort asc, code asc')->field('code,parent_code,name')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $parents = [];
        try {
            $pRows = Db::table('msd_cate_def')->where('tier', 1)->field('code,name')->select()->toArray();
            foreach ($pRows as $p) {
                $parents[(string)$p['code']] = (string)$p['name'];
            }
        } catch (\Throwable $e) {
            $parents = [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'code' => (string)$r['code'],
                'name' => (string)$r['name'],
                'parent_code' => (string)$r['parent_code'],
                'parent_name' => $parents[(string)$r['parent_code']] ?? '',
            ];
        }
        return $out;
    }

    /** 单个 v3 二级分类（msd_cate_def tier=2） */
    public static function cateDefRow(string $code): ?array
    {
        if (!preg_match('/^\d{4}$/', $code)) {
            return null;
        }
        try {
            $row = Db::table('msd_cate_def')->where('code', $code)->where('tier', 2)->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * v3 二级 code → 旧分类 cate_id 映射（schema cate_map / 自动带出用）。
     * 规则：① msd_cate_migrate_map（migrated=1）中同一 code 的多个旧 id 取最小（与契约示例一致）；
     *       ② 未映射 code 用「旧分类名唯一匹配」兜底（如 9901 待归类→67、9903 新品→69、9904 其他→71）。
     * @return array<string,int>
     */
    public static function cateMap(): array
    {
        $map = [];
        // 2026-12-27 分类树重建：优先取当前启用（is_show=1）的新平台类目 id；历史旧类目 id 仅作兜底
        $visibleIds = [];
        foreach (self::platformCategories() as $r) {
            $visibleIds[(int)$r['store_category_id']] = true;
        }
        $mapVisible = [];
        $rows = self::migrateMapRows();
        foreach ($rows as $r) {
            $code = (string)$r['new_code'];
            $old = (int)$r['old_category_id'];
            if ($code === '' || $old <= 0) {
                continue;
            }
            $isVisible = isset($visibleIds[$old]);
            if (!isset($map[$code])) {
                $map[$code] = $old;
                $mapVisible[$code] = $isVisible;
            } elseif ($isVisible && empty($mapVisible[$code])) {
                $map[$code] = $old;
                $mapVisible[$code] = true;
            } elseif ($isVisible === !empty($mapVisible[$code]) && $old < $map[$code]) {
                $map[$code] = $old;
            }
        }
        // 名称唯一匹配兜底（仅对尚未映射的 v3 码）
        try {
            $oldByName = [];
            foreach (self::platformCategories() as $r) {
                $oldByName[(string)$r['cate_name']][] = (int)$r['store_category_id'];
            }
            foreach (self::cateV3List() as $v3) {
                $code = (string)$v3['code'];
                if (isset($map[$code])) {
                    continue;
                }
                $name = (string)$v3['name'];
                if (isset($oldByName[$name]) && count($oldByName[$name]) === 1) {
                    $map[$code] = (int)$oldByName[$name][0];
                }
            }
        } catch (\Throwable $e) {
        }
        // V5.1 P0 兜底：未映射的 v3 二级分类 → 统一归「待归类」旧分类。
        // 原因：v3 分类树 46 个二级里部分暂无旧分类对应（msd_cate_migrate_map 主键为 old_category_id，
        // 无法多个 code 映射同一旧 id），前端 cateV3.oldIdOf() 会返回 0 并报「分类服务未就绪」，
        // 导致商户无法发布商品。此处后端直接给出兜底 id，保证 cate_id>0 可提交。
        try {
            $fallbackId = 0;
            foreach (self::platformCategories() as $r) {
                if ((string)$r['cate_name'] === '待归类') {
                    $fallbackId = (int)$r['store_category_id'];
                    break;
                }
            }
            if ($fallbackId > 0) {
                foreach (self::cateV3List() as $v3) {
                    $code = (string)($v3['code'] ?? '');
                    if (strlen($code) === 4 && !isset($map[$code])) {
                        $map[$code] = $fallbackId;
                    }
                }
            }
        } catch (\Throwable $e) {
        }
        ksort($map);
        return $map;
    }

    /** code → 候选旧分类列表（一个 v3 码可能对应多个旧分类；供前端在多个中让运营选择） */
    public static function cateMapOptions(): array
    {
        $out = [];
        $migrate = [];
        $rows = self::migrateMapRows();
        foreach ($rows as $r) {
            $code = (string)$r['new_code'];
            $old = (int)$r['old_category_id'];
            if ($code !== '' && $old > 0) {
                $migrate[$code][$old] = true;
            }
        }
        $byId = [];
        foreach (self::platformCategories() as $r) {
            $byId[(int)$r['store_category_id']] = $r;
        }
        $all = config('attr_templates');
        if (!is_array($all)) {
            $all = [];
        }
        $nameMatch = [];
        $oldByName = [];
        foreach ($byId as $id => $r) {
            $oldByName[(string)$r['cate_name']][] = $id;
        }
        foreach (self::cateV3List() as $v3) {
            $code = (string)$v3['code'];
            $ids = [];
            if (!empty($migrate[$code])) {
                $ids = array_keys($migrate[$code]);
                sort($ids);
            } else {
                $name = (string)$v3['name'];
                if (isset($oldByName[$name]) && count($oldByName[$name]) === 1) {
                    $ids = $oldByName[$name];
                }
            }
            if (!$ids) {
                continue;
            }
            $items = [];
            foreach ($ids as $id) {
                $row = $byId[$id] ?? null;
                if (!$row) {
                    continue;
                }
                $parent = $byId[(int)$row['pid']] ?? null;
                $items[] = [
                    'cate_id' => $id,
                    'cate_name' => (string)$row['cate_name'],
                    'parent_name' => $parent ? (string)$parent['cate_name'] : '',
                    'has_attr_tpl' => isset($all[(string)$row['cate_name']]),
                ];
            }
            if ($items) {
                $out[$code] = $items;
            }
        }
        ksort($out);
        return $out;
    }

    /** 旧分类 cate_id → 对应 v3 二级 code 列表（自动带出 cate_code 用） */
    public static function v3CodesForOldCate(int $oldId): array
    {
        if ($oldId <= 0) {
            return [];
        }
        $codes = [];
        foreach (self::migrateMapRows() as $r) {
            if ((int)$r['old_category_id'] === $oldId && (string)$r['new_code'] !== '') {
                $codes[(string)$r['new_code']] = true;
            }
        }
        // 名称唯一匹配（反向）
        try {
            $row = self::platformCategoryRow($oldId);
            if ($row) {
                $name = (string)$row['cate_name'];
                $hits = [];
                foreach (self::cateV3List() as $v3) {
                    if ((string)$v3['name'] === $name) {
                        $hits[] = (string)$v3['code'];
                    }
                }
                if (count($hits) === 1 && !isset($codes[$hits[0]])) {
                    // 仅当该 v3 码未映射到其它旧分类时才采用同名匹配
                    $map = self::cateMap();
                    if (($map[$hits[0]] ?? 0) === $oldId) {
                        $codes[$hits[0]] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
        }
        return array_map('strval', array_keys($codes));
    }

    /** 迁移映射行（msd_cate_migrate_map；无 eb_ 前缀） */
    private static function migrateMapRows(): array
    {
        try {
            return Db::table('msd_cate_migrate_map')->where('migrated', 1)
                ->order('old_category_id asc')->field('old_category_id,old_name,new_code')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 启用且未删除的商户下拉（is_del=0 AND status=1 AND mer_state=1） */
    public static function enabledMerchants(): array
    {
        try {
            $rows = Db::name('merchant')->where('is_del', 0)->where('status', 1)->where('mer_state', 1)
                ->order('mer_id asc')->field('mer_id,mer_name')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['mer_id' => (int)$r['mer_id'], 'mer_name' => (string)$r['mer_name']];
        }
        return $out;
    }

    /** 单商户行（不校验启用；供 schema/日志用） */
    public static function merchantRow(int $merId): ?array
    {
        if ($merId <= 0) {
            return null;
        }
        try {
            $row = Db::name('merchant')->where('mer_id', $merId)
                ->field('mer_id,mer_name,status,mer_state,is_del')->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 商户默认值：配送方式按「商户类型 / 同城履约能力」定（2026-12-20 老板口径 1+2+3）。
     *
     * 改前：取该商户最近一件商品的 delivery_way（无则 [1]）—— 结果可能是历史脏值（如只有 '3'、或 NULL），
     *       也可能把「上架商品的偶然选择」当成商户能力，与老板「同城商户默认勾同城、快递商户默认勾快递、
     *       自提始终可选、**不是全选 3 种**」的口径不一致。
     * 改后：与商户端新建商品同一真源 MerchantLocalDeliveryService::defaultWays()
     *       有同城履约能力 → [1,3]；否则 → [1,2]。
     */
    public static function merchantDefaults(int $merId): array
    {
        $delivery = MerchantLocalDeliveryService::defaultWays($merId);
        return ['delivery_way' => $delivery];
    }

    /** 表单默认值（契约 §6.1 defaults） */
    public static function baseDefaults(): array
    {
        return [
            'unit_name' => '件',
            'spec_type' => 0,
            'once_min_count' => 1,
            'is_show' => 0,
            'delivery_way' => [3], // 2026-12-27：先只支持同城配送
            'delivery_free' => 1,
            'temp_id' => 0,
            'pay_limit' => 0,
            'is_price_negotiable' => 0,
            'price_negotiable_text' => [],
            'is_import' => 0,
            'storage_temp' => '-18℃冷冻',
            'customer_types' => self::CUSTOMER_TYPES,
            'tier_min_qty' => 1,
        ];
    }

    /** 客户类型选项（key/label） */
    public static function customerTypeOptions(): array
    {
        $out = [];
        foreach (self::CUSTOMER_TYPES as $k) {
            $out[] = ['key' => $k, 'label' => self::CUSTOMER_TYPE_TEXT[$k] ?? $k];
        }
        return $out;
    }

    /** 表单字段元数据（fields；与 limits/options 一致；完整校验以服务端为准） */
    private static function fieldDefs(): array
    {
        $f = function (string $name, string $type, int $required = 0, array $extra = []): array {
            return array_merge(['name' => $name, 'type' => $type, 'required' => $required], $extra);
        };
        return [
            'store_name' => $f('商品名称', 'text', 1, ['max' => 60, 'group' => 'basic']),
            'store_info' => $f('卖点/简介', 'textarea', 0, ['max' => 120, 'group' => 'basic']),
            'keyword' => $f('关键词', 'text', 0, ['max' => 60, 'group' => 'basic']),
            'unit_name' => $f('销售单位', 'enum', 1, ['max' => 8, 'options' => self::UNIT_OPTIONS, 'allow_custom' => true, 'group' => 'basic', 'hint' => '可选常用单位，也可直接输入自定义单位（1–8 字）；支持中文/字母/数字及 . / - ×']),
            'cate_id' => $f('旧平台分类', 'enum', 1, ['group' => 'basic', 'hint' => '决定类目属性模板；必选']),
            'cate_code' => $f('v3 二级分类', 'enum', 1, ['group' => 'basic', 'max' => 4, 'hint' => '提交审核必填；草稿可空（无映射时）']),
            'attrs' => $f('类目属性', 'object', 0, ['group' => 'attr', 'hint' => '模板 required=1/条件必填在提交时强制']),
            'spec_type' => $f('规格类型', 'enum', 1, ['group' => 'spec', 'options' => [0, 1]]),
            'attr' => $f('规格组', 'array', 0, ['group' => 'spec', 'hint' => 'spec_type=1 必填']),
            'attrValue' => $f('SKU 行', 'array', 1, ['group' => 'spec', 'min' => 1, 'max' => 50]),
            'tiers' => $f('四类客户档位价', 'array', 0, ['group' => 'spec', 'hint' => '提交：每可见 SKU×4 类×≥1 档']),
            'cost' => $f('红线价（供货价，SKU 级）', 'money', 0, ['group' => 'spec', 'hint' => '提交：每 SKU cost>0 且 price≥cost']),
            'min_price' => $f('最低批发价', 'money', 0, ['group' => 'spec']),
            'ot_price' => $f('市场价/划线价', 'money', 0, ['group' => 'spec']),
            'bar_code' => $f('商品 69 码', 'text', 0, ['group' => 'spec', 'max' => 13]),
            'images_main' => $f('主图', 'images', 1, ['group' => 'basic', 'min' => 1, 'max' => 3, 'hint' => '草稿也需 ≥1 张']),
            'images_detail' => $f('详情图', 'images', 0, ['group' => 'detail', 'max' => 9]),
            'images_shot' => $f('实拍图', 'images', 0, ['group' => 'detail', 'max' => 3]),
            'video_link' => $f('商品视频', 'text', 0, ['group' => 'basic', 'max' => 200]),
            'video_cover' => $f('视频封面', 'text', 0, ['group' => 'basic', 'max' => 255]),
            'content_text' => $f('详情描述', 'textarea', 0, ['group' => 'detail', 'max' => 2000]),
            'product_params' => $f('单品参数', 'object', 0, ['group' => 'detail']),
            'frozen_attrs' => $f('冻品/仓储属性', 'object', 0, ['group' => 'compliance', 'hint' => 'shelf_life/storage_temp 属资料完整度核心项；1.0.273 5+2 合规必填 5 项：净含量/保质期/产地/生产商/贮存条件（storage→storage_temp）；SC/执行标准/包装图选填']),
            'storage' => $f('贮存条件', 'text', 1, ['group' => 'compliance', 'max' => 64, 'hint' => '5+2 必填；映射 ext.storage_temp（兼容旧 storage_temp）']),
            'exec_standard' => $f('执行标准（选填）', 'text', 0, ['group' => 'compliance', 'max' => 64, 'hint' => '5+2 选填；映射 ext.exec_standard']),
            'box_spec' => $f('每件内装数/箱规（选填）', 'text', 0, ['group' => 'spec', 'max' => 64, 'hint' => '映射 ext.box_spec，如 20包/件']),
            'compliance' => $f('合规信息', 'object', 0, ['group' => 'compliance']),
            'delivery_way' => $f('配送方式', 'multi', 1, ['group' => 'basic', 'options' => self::DELIVERY_WAY_OPTIONS]),
            'delivery_free' => $f('包邮', 'bool', 0, ['group' => 'basic', 'hint' => 'P1b-2a 固定 1']),
            'is_price_negotiable' => $f('价格面议', 'bool', 1, ['group' => 'spec']),
            'once_min_count' => $f('起批量', 'int', 0, ['group' => 'spec']),
        ];
    }

    /** 已保存类目属性（key → value） */
    public static function savedAttrValues(int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }
        $out = [];
        try {
            $rows = Db::name('meishida_product_attr_value')->alias('v')
                ->leftJoin('meishida_attr_def d', 'd.attr_id = v.attr_id')
                ->where('v.product_id', $productId)
                ->field('d.attr_key,v.value_text,v.value_num')
                ->select()->toArray();
            foreach ($rows as $r) {
                $k = (string)($r['attr_key'] ?? '');
                if ($k === '') {
                    continue;
                }
                if ($r['value_text'] !== null && trim((string)$r['value_text']) !== '') {
                    $out[$k] = (string)$r['value_text'];
                } elseif ($r['value_num'] !== null) {
                    $out[$k] = (string)$r['value_num'];
                } else {
                    $out[$k] = '';
                }
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 属性模板（list + saved）；values 用于条件必填求值（is_import） */
    public static function attrTplFor(int $cateId, int $productId = 0, array $values = []): array
    {
        $list = [];
        if ($cateId > 0) {
            try {
                $res = app()->make(AttrTemplateService::class)->forCate($cateId, $values);
                $list = $res['list'] ?? [];
            } catch (\Throwable $e) {
                $list = [];
            }
        }
        return [
            'list' => $list,
            'saved' => $productId > 0 ? self::savedAttrValues($productId) : [],
        ];
    }

    /** 分类映射建议（detail 回显用）：当前 cate_id/cate_code 与映射互相补全 */
    public static function cateMapSuggest(int $cateId, string $cateCode): array
    {
        $map = self::cateMap();
        $suggestCode = $cateCode;
        $suggestId = $cateId;
        if ($suggestCode === '' && $cateId > 0) {
            $codes = self::v3CodesForOldCate($cateId);
            if (count($codes) === 1) {
                $suggestCode = (string)$codes[0];
            }
        }
        if ($suggestCode !== '' && isset($map[$suggestCode])) {
            // 若当前旧分类已是该 code 的合法映射之一则保留当前；否则给建议最小 id
            $opts = self::cateMapOptions()[$suggestCode] ?? [];
            $valid = [];
            foreach ($opts as $o) {
                $valid[] = (int)$o['cate_id'];
            }
            if ($cateId <= 0 || ($valid && !in_array($cateId, $valid, true))) {
                $suggestId = (int)$map[$suggestCode];
            }
        }
        return [
            'cate_id' => $suggestId,
            'cate_code' => $suggestCode,
            'mapped' => ($suggestCode !== '' && isset($map[$suggestCode])),
        ];
    }

    /** 管理员显示名（real_name 优先，其次 account；仅内部展示；不返回手机号等 PII） */
    public static function adminName(int $adminId): string
    {
        if ($adminId <= 0) {
            return '';
        }
        try {
            $row = Db::name('system_admin')->where('admin_id', $adminId)
                ->field('admin_id,account,real_name')->find();
            if (!$row) {
                return '';
            }
            $name = trim((string)($row['real_name'] ?? ''));
            if ($name === '') {
                $name = trim((string)($row['account'] ?? ''));
            }
            return $name;
        } catch (\Throwable $e) {
            return '';
        }
    }
}
