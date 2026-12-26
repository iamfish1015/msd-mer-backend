<?php
// +----------------------------------------------------------------------
// | 每食达 V5 · 关键操作审计
// | AuditCodes：操作码真源（枚举 + 域/模块/动作 + 快照白名单 + 敏感标记）
// | 原则：业务代码只允许用常量，禁止手写字符串，保证可筛选、可翻译、可导出
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

/**
 * 操作码字典
 *
 * 命名：{域}.{对象}.{动作}；动词表固定：
 * create / update / delete / audit.approve / audit.reject / shelf.on / shelf.off /
 * ship / cancel / refund.approve / refund.reject / withdraw.approve / withdraw.reject /
 * ratio.update / perm.update / import / batch.*
 *
 * META 每项字段：
 *  - domain         业务域（页面「模块」筛选）
 *  - module         旧字段 module（兼容 /sys/meishida/oplog/lst 老查询）
 *  - action         旧字段 action
 *  - label          中文名（页面「操作」列，不靠自由文本）
 *  - target_type    对象类型
 *  - fields         改前改后快照白名单（只有这些字段进 before_json/after_json/diff_json）
 *  - sensitive      该操作可能携带的敏感字段名（写入前强制走 AuditSanitizer）
 *  - priority       P0 必埋 / P1 建议埋
 */
class AuditCodes
{
    /** ==== 来源端 ==== */
    const SRC_PLATFORM = 'platform';
    const SRC_MERCHANT = 'merchant';
    const SRC_STAFF    = 'staff';
    const SRC_API      = 'api';
    const SRC_CRON     = 'cron';
    const SRC_SYSTEM   = 'system';

    /** ==== 操作人类型 ==== */
    const OP_PLATFORM_ADMIN = 'platform_admin';
    const OP_MERCHANT_ADMIN = 'merchant_admin';
    const OP_MERCHANT_STAFF = 'merchant_staff';
    const OP_USER           = 'user';
    const OP_SYSTEM         = 'system';

    /** ==== 结果 ==== */
    const RESULT_OK   = 1;
    const RESULT_FAIL = 0;

    /** ==== 商品域 ==== */
    const PRODUCT_PRICE_UPDATE   = 'product.price.update';
    const PRODUCT_PRICE_BATCH    = 'product.price.batch';
    const PRODUCT_AUDIT_APPROVE  = 'product.audit.approve';
    const PRODUCT_AUDIT_REJECT   = 'product.audit.reject';
    const PRODUCT_SHELF_ON       = 'product.shelf.on';
    const PRODUCT_SHELF_OFF      = 'product.shelf.off';
    const PRODUCT_SHELF_FORCE_OFF = 'product.shelf.force_off';
    const PRODUCT_STOCK_UPDATE   = 'product.stock.update';
    const PRODUCT_DELETE         = 'product.delete';
    const PRODUCT_RESTORE        = 'product.restore';
    const PRODUCT_IMPORT         = 'product.import';
    const PRODUCT_EXT_UPDATE     = 'product.ext.update';
    // 商品审核 AI 助手（D-16，2026-12-20）：代填 / 撤回 / 绿道 / 抽检驳回
    const PRODUCT_AUDIT_AUTOFILL        = 'product.audit.autofill';
    const PRODUCT_AUDIT_AUTOFILL_REVERT = 'product.audit.autofill.revert';
    const PRODUCT_AUDIT_GREENPASS       = 'product.audit.greenpass';
    const PRODUCT_AUDIT_SAMPLE_REJECT   = 'product.audit.sample.reject';

    /** ==== 订单/售后 ==== */
    const ORDER_CANCEL           = 'order.cancel';
    const ORDER_SHIP             = 'order.ship';
    const ORDER_CANCEL_SHIPMENT  = 'order.cancel_shipment';
    const ORDER_REMARK           = 'order.remark';
    const ORDER_DELETE           = 'order.delete';
    const REFUND_AUDIT_APPROVE   = 'refund.audit.approve';
    const REFUND_AUDIT_REJECT    = 'refund.audit.reject';
    const AFTERSALE_AUDIT        = 'aftersale.audit';

    /** ==== 员工/权限 ==== */
    const STAFF_CREATE           = 'staff.create';
    const STAFF_PERM_UPDATE      = 'staff.perm.update';
    const STAFF_DISABLE          = 'staff.disable';
    const STAFF_RATIO_UPDATE     = 'staff.ratio.update';
    const ROLE_PERM_UPDATE       = 'role.perm.update';

    /** ==== 分润/财务 ==== */
    const PROFIT_RULE_UPDATE     = 'profit.rule.update';
    const PROFIT_RULE_AUDIT      = 'profit.rule.audit';
    const PROFIT_OVERRIDE_UPDATE = 'profit.override.update';
    const WITHDRAW_AUDIT_APPROVE = 'withdraw.audit.approve';
    const WITHDRAW_AUDIT_REJECT  = 'withdraw.audit.reject';
    const SETTLEMENT_APPROVE     = 'settlement.approve';

    /** ==== 商户/入驻 ==== */
    const MERCHANT_STATUS_UPDATE = 'merchant.status.update';
    // 2026-12-21（B1 商户停用功能）：平台超管停用/启用商户，拆成两个码。
    // 拆码原因：列表/详情要判定「平台停用中」（= 最近一条启停审计是 disable），
    // 一个 status.update 码分不出方向；同时让操作日志能按「停用」「启用」筛选。
    const MERCHANT_DISABLE       = 'merchant.disable';
    const MERCHANT_ENABLE        = 'merchant.enable';
    const JOIN_AUDIT_APPROVE     = 'join.audit.approve';
    const JOIN_AUDIT_REJECT      = 'join.audit.reject';

    /** ==== 营销/其他 ==== */
    const COUPON_SEND            = 'coupon.send';
    const AI_REVIEW_ADOPT        = 'ai.review.adopt';

    protected static $meta = null;

    /**
     * 全量字典
     * @return array<string,array>
     */
    public static function meta(): array
    {
        if (self::$meta !== null) {
            return self::$meta;
        }
        self::$meta = [
            self::PRODUCT_PRICE_UPDATE => [
                'domain' => 'product', 'module' => 'product', 'action' => 'price.update',
                'label' => '商品改价', 'target_type' => 'product',
                'fields' => ['price', 'ot_price', 'cost', 'min_price', 'is_show'],
                'sensitive' => ['cost'], 'priority' => 'P0',
            ],
            self::PRODUCT_PRICE_BATCH => [
                'domain' => 'product', 'module' => 'product', 'action' => 'price.batch',
                'label' => '批量改价', 'target_type' => 'product',
                'fields' => ['count', 'percent', 'fields', 'min_price'], 'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_AUDIT_APPROVE => [
                'domain' => 'product', 'module' => 'product', 'action' => 'audit.approve',
                'label' => '商品审核通过', 'target_type' => 'product',
                'fields' => ['audit_status', 'is_show', 'status', 'reject_reason', 'quality_score'],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_AUDIT_REJECT => [
                'domain' => 'product', 'module' => 'product', 'action' => 'audit.reject',
                'label' => '商品审核驳回', 'target_type' => 'product',
                'fields' => ['audit_status', 'is_show', 'reject_reason'],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_SHELF_ON => [
                'domain' => 'product', 'module' => 'product', 'action' => 'shelf.on',
                'label' => '商品上架', 'target_type' => 'product',
                'fields' => ['is_show', 'status', 'mer_status', 'audit_status'],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_SHELF_OFF => [
                'domain' => 'product', 'module' => 'product', 'action' => 'shelf.off',
                'label' => '商品下架', 'target_type' => 'product',
                'fields' => ['is_show', 'status'], 'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_SHELF_FORCE_OFF => [
                'domain' => 'product', 'module' => 'product', 'action' => 'shelf.force_off',
                'label' => '平台强制下架', 'target_type' => 'product',
                'fields' => ['is_show', 'status', 'reject_reason'], 'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_STOCK_UPDATE => [
                'domain' => 'product', 'module' => 'product', 'action' => 'stock.update',
                'label' => '库存改动', 'target_type' => 'product_sku',
                'fields' => ['stock', 'sku', 'unique'], 'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_DELETE => [
                'domain' => 'product', 'module' => 'product', 'action' => 'delete',
                'label' => '商品删除', 'target_type' => 'product',
                'fields' => ['is_del', 'is_show'], 'sensitive' => [], 'priority' => 'P1',
            ],
            self::PRODUCT_RESTORE => [
                'domain' => 'product', 'module' => 'product', 'action' => 'restore',
                'label' => '商品恢复', 'target_type' => 'product',
                'fields' => ['is_del'], 'sensitive' => [], 'priority' => 'P1',
            ],
            self::PRODUCT_IMPORT => [
                'domain' => 'product', 'module' => 'product', 'action' => 'import',
                'label' => '商品批量导入', 'target_type' => 'product',
                'fields' => ['total', 'success', 'failed', 'batch_no'], 'sensitive' => [], 'priority' => 'P1',
            ],
            self::PRODUCT_EXT_UPDATE => [
                'domain' => 'product', 'module' => 'product', 'action' => 'ext.update',
                'label' => '商品扩展资料改动', 'target_type' => 'product',
                'fields' => ['box_spec', 'net_content', 'origin', 'shelf_life', 'storage_temp', 'is_import'],
                'sensitive' => [], 'priority' => 'P1',
            ],
            self::ORDER_CANCEL => [
                'domain' => 'order', 'module' => 'order', 'action' => 'cancel',
                'label' => '取消订单', 'target_type' => 'order',
                'fields' => ['status', 'cancel_reason', 'pay_price', 'refund_price'],
                'sensitive' => ['buyer_phone', 'user_phone', 'user_address'], 'priority' => 'P0',
            ],
            self::ORDER_SHIP => [
                'domain' => 'order', 'module' => 'order', 'action' => 'ship',
                'label' => '订单发货', 'target_type' => 'order',
                'fields' => ['status', 'delivery_type', 'delivery_name', 'delivery_id', 'express_no', 'remark'],
                'sensitive' => ['receiver_phone', 'user_phone', 'receiver_address', 'user_address'], 'priority' => 'P0',
            ],
            self::ORDER_CANCEL_SHIPMENT => [
                'domain' => 'order', 'module' => 'order', 'action' => 'cancel_shipment',
                'label' => '撤销发货', 'target_type' => 'order',
                'fields' => ['status', 'express_no'], 'sensitive' => [], 'priority' => 'P1',
            ],
            self::ORDER_REMARK => [
                'domain' => 'order', 'module' => 'order', 'action' => 'remark',
                'label' => '订单备注', 'target_type' => 'order',
                'fields' => ['remark'], 'sensitive' => [], 'priority' => 'P1',
            ],
            self::ORDER_DELETE => [
                'domain' => 'order', 'module' => 'order', 'action' => 'delete',
                'label' => '订单删除', 'target_type' => 'order',
                'fields' => ['order_id', 'order_sn', 'paid', 'status', 'pay_price', 'is_system_del'],
                'sensitive' => [], 'priority' => 'P1',
            ],
            self::REFUND_AUDIT_APPROVE => [
                'domain' => 'order', 'module' => 'refund', 'action' => 'audit.approve',
                'label' => '退款审核通过', 'target_type' => 'refund',
                'fields' => ['refund_status', 'refund_price', 'refund_type', 'remark'],
                'sensitive' => ['bank_card', 'payee_name', 'user_phone'], 'priority' => 'P0',
            ],
            self::REFUND_AUDIT_REJECT => [
                'domain' => 'order', 'module' => 'refund', 'action' => 'audit.reject',
                'label' => '退款驳回', 'target_type' => 'refund',
                'fields' => ['refund_status', 'fail_message'],
                'sensitive' => ['user_phone'], 'priority' => 'P0',
            ],
            self::AFTERSALE_AUDIT => [
                'domain' => 'order', 'module' => 'aftersale', 'action' => 'audit',
                'label' => '售后审核', 'target_type' => 'aftersale',
                'fields' => ['status', 'audit_result', 'remark'],
                'sensitive' => ['user_phone'], 'priority' => 'P1',
            ],
            self::STAFF_CREATE => [
                'domain' => 'staff', 'module' => 'staff', 'action' => 'create',
                'label' => '新增员工', 'target_type' => 'staff',
                'fields' => ['account', 'real_name', 'phone', 'group_id', 'status'],
                'sensitive' => ['phone', 'real_name'], 'priority' => 'P0',
            ],
            self::STAFF_PERM_UPDATE => [
                'domain' => 'staff', 'module' => 'staff', 'action' => 'perm.update',
                'label' => '改员工权限', 'target_type' => 'staff',
                'fields' => ['group_id', 'role_id', 'roles', 'status'],
                'sensitive' => ['phone'], 'priority' => 'P0',
            ],
            self::STAFF_DISABLE => [
                'domain' => 'staff', 'module' => 'staff', 'action' => 'disable',
                'label' => '停用/删除员工', 'target_type' => 'staff',
                'fields' => ['status', 'is_del'], 'sensitive' => ['phone'], 'priority' => 'P0',
            ],
            self::STAFF_RATIO_UPDATE => [
                'domain' => 'staff', 'module' => 'staff', 'action' => 'ratio.update',
                'label' => '改员工分润比例', 'target_type' => 'staff',
                'fields' => ['profit_ratio', 'rate', 'max_rate', 'remark'],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::ROLE_PERM_UPDATE => [
                'domain' => 'staff', 'module' => 'role', 'action' => 'perm.update',
                'label' => '改角色权限点', 'target_type' => 'role',
                'fields' => ['role_name', 'rules', 'rule_count', 'status'],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PROFIT_RULE_UPDATE => [
                'domain' => 'finance', 'module' => 'profit', 'action' => 'rule.update',
                'label' => '改分润规则', 'target_type' => 'profit_rule',
                'fields' => ['rule_name', 'role_type', 'ratio', 'tier', 'status', 'effect_at'],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PROFIT_RULE_AUDIT => [
                'domain' => 'finance', 'module' => 'profit', 'action' => 'rule.audit',
                'label' => '分润规则审核', 'target_type' => 'profit_rule',
                'fields' => ['audit_status', 'audit_remark', 'ratio'],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PROFIT_OVERRIDE_UPDATE => [
                'domain' => 'finance', 'module' => 'profit', 'action' => 'override.update',
                'label' => '改分润例外', 'target_type' => 'profit_rule',
                'fields' => ['merchant_id', 'role_type', 'ratio', 'remark'],
                'sensitive' => [], 'priority' => 'P1',
            ],
            self::WITHDRAW_AUDIT_APPROVE => [
                'domain' => 'finance', 'module' => 'withdraw', 'action' => 'audit.approve',
                'label' => '提现审核通过', 'target_type' => 'withdraw',
                'fields' => ['status', 'amount', 'payee_name', 'bank_card', 'pay_time'],
                'sensitive' => ['bank_card', 'payee_name', 'payee_account'], 'priority' => 'P0',
            ],
            self::WITHDRAW_AUDIT_REJECT => [
                'domain' => 'finance', 'module' => 'withdraw', 'action' => 'audit.reject',
                'label' => '提现审核驳回', 'target_type' => 'withdraw',
                'fields' => ['status', 'amount', 'reject_reason'],
                'sensitive' => ['bank_card', 'payee_name'], 'priority' => 'P0',
            ],
            self::SETTLEMENT_APPROVE => [
                'domain' => 'finance', 'module' => 'settlement', 'action' => 'approve',
                'label' => '结算审核/打款', 'target_type' => 'settlement',
                'fields' => ['status', 'amount', 'batch_no', 'pay_time'],
                'sensitive' => ['bank_card', 'payee_name'], 'priority' => 'P1',
            ],
            self::MERCHANT_STATUS_UPDATE => [
                'domain' => 'merchant', 'module' => 'merchant', 'action' => 'status.update',
                'label' => '品牌启用/暂停/关闭', 'target_type' => 'merchant',
                'fields' => ['status', 'is_del', 'mer_name', 'contact_phone'],
                'sensitive' => ['contact_phone', 'phone'], 'priority' => 'P0',
            ],
            // 2026-12-21（B1）：平台超管停用/启用商户。
            // fields 是 after_json/before_json 的白名单：status(营业位) / mer_state(商户自开关) /
            // platform_disabled(平台停用标记) / prev_status(停用前营业位) / off_shelf_count(本次下架件数) /
            // product_total / on_shelf_count_total / mer_status_normal_count / reason(停用原因) / mer_name。
            // 不含手机号等 PII；sensitive 保留兜底擦除。
            self::MERCHANT_DISABLE => [
                'domain' => 'merchant', 'module' => 'merchant', 'action' => 'disable',
                'label' => '平台停用品牌（仅超管）', 'target_type' => 'merchant',
                'fields' => [
                    'status', 'status_text', 'mer_state', 'state', 'mer_name',
                    'platform_disabled', 'prev_status', 'off_shelf_count',
                    'product_total', 'on_shelf_count_total', 'mer_status_normal_count', 'reason',
                ],
                'sensitive' => ['contact_phone', 'phone'], 'priority' => 'P0',
            ],
            self::MERCHANT_ENABLE => [
                'domain' => 'merchant', 'module' => 'merchant', 'action' => 'enable',
                'label' => '平台启用品牌（仅超管）', 'target_type' => 'merchant',
                'fields' => [
                    'status', 'status_text', 'mer_state', 'state', 'mer_name',
                    'platform_disabled', 'prev_status', 'off_shelf_count',
                    'product_total', 'on_shelf_count_total', 'mer_status_normal_count', 'reason',
                ],
                'sensitive' => ['contact_phone', 'phone'], 'priority' => 'P0',
            ],
            self::JOIN_AUDIT_APPROVE => [
                'domain' => 'merchant', 'module' => 'join', 'action' => 'audit.approve',
                'label' => '入驻审核通过', 'target_type' => 'join_apply',
                'fields' => ['status', 'audit_status', 'mer_name', 'apply_no'],
                'sensitive' => ['id_card', 'license_no', 'contact_phone', 'legal_name'], 'priority' => 'P0',
            ],
            self::JOIN_AUDIT_REJECT => [
                'domain' => 'merchant', 'module' => 'join', 'action' => 'audit.reject',
                'label' => '入驻审核驳回/退回', 'target_type' => 'join_apply',
                'fields' => ['status', 'audit_status', 'reject_reason', 'apply_no'],
                'sensitive' => ['id_card', 'contact_phone'], 'priority' => 'P0',
            ],
            self::COUPON_SEND => [
                'domain' => 'marketing', 'module' => 'coupon', 'action' => 'send',
                'label' => '优惠券发放', 'target_type' => 'coupon',
                'fields' => ['count', 'coupon_id', 'receive_type'],
                'sensitive' => [], 'priority' => 'P1',
            ],
            self::AI_REVIEW_ADOPT => [
                'domain' => 'product', 'module' => 'product', 'action' => 'ai.adopt',
                'label' => 'AI 初审建议采纳', 'target_type' => 'product',
                'fields' => ['score', 'conclusion', 'adopted'],
                'sensitive' => [], 'priority' => 'P1',
            ],
            // ===== 商品审核 AI 助手（D-16；2026-12-20）=====
            // before/after 字段白名单：B 类可代填字段 + 绿道状态位；价格/供货价/SC/证照
            // 永不进入白名单（即使调用方误传也会被 scrubFields 丢掉）。
            self::PRODUCT_AUDIT_AUTOFILL => [
                'domain' => 'product', 'module' => 'product_audit', 'action' => 'autofill',
                'label' => '平台代填商品资料（B 类字段）', 'target_type' => 'product',
                'fields' => [
                    'batch_id', 'fields', 'field_count', 'codes', 'field', 'status',
                    'box_spec', 'net_content', 'shelf_life', 'storage_temp',
                    'origin', 'producer', 'exec_standard', 'cate_attr', 'notify_status',
                ],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_AUDIT_AUTOFILL_REVERT => [
                'domain' => 'product', 'module' => 'product_audit', 'action' => 'autofill.revert',
                'label' => '撤回平台代填商品资料', 'target_type' => 'product',
                'fields' => [
                    'batch_id', 'fields', 'field_count', 'codes', 'field', 'status',
                    'box_spec', 'net_content', 'shelf_life', 'storage_temp',
                    'origin', 'producer', 'exec_standard', 'cate_attr', 'notify_status',
                ],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_AUDIT_GREENPASS => [
                'domain' => 'product', 'module' => 'product_audit', 'action' => 'greenpass',
                'label' => '商品绿道自动通过（A 类，带抽检）', 'target_type' => 'product',
                'fields' => [
                    'audit_status', 'is_show', 'pending_verify', 'sample_id',
                    'is_sampled', 'sample_rate', 'fixed_codes', 'status',
                ],
                'sensitive' => [], 'priority' => 'P0',
            ],
            self::PRODUCT_AUDIT_SAMPLE_REJECT => [
                'domain' => 'product', 'module' => 'product_audit', 'action' => 'sample.reject',
                'label' => '绿道抽检不通过（回滚商品 + 字典降级）', 'target_type' => 'product',
                'fields' => [
                    'audit_status', 'is_show', 'pending_verify', 'sample_id',
                    'degrade_codes', 'reason', 'status',
                ],
                'sensitive' => [], 'priority' => 'P0',
            ],
        ];
        return self::$meta;
    }

    /**
     * 取单个操作码元信息；不存在的码返回 null（由 AuditService 兜底成 legacy 行）
     * @param string $opCode
     * @return array|null
     */
    public static function get(string $opCode): ?array
    {
        $meta = self::meta();
        return $meta[$opCode] ?? null;
    }

    /**
     * op_code 是否存在
     */
    public static function has(string $opCode): bool
    {
        return isset(self::meta()[$opCode]);
    }

    /**
     * 按域取操作码（页面「模块」下拉的联动项）
     * @return array<string,string> op_code => label
     */
    public static function byDomain(string $domain = ''): array
    {
        $out = [];
        foreach (self::meta() as $code => $m) {
            if ($domain === '' || $m['domain'] === $domain) {
                $out[$code] = $m['label'];
            }
        }
        return $out;
    }

    /**
     * 全量 op_code => 中文名（导出/翻译用）
     */
    public static function labels(): array
    {
        $out = [];
        foreach (self::meta() as $code => $m) {
            $out[$code] = $m['label'];
        }
        return $out;
    }

    /**
     * 域枚举
     */
    public static function domains(): array
    {
        $out = [];
        foreach (self::meta() as $m) {
            $out[$m['domain']] = true;
        }
        return array_keys($out);
    }

    /**
     * 中文名（未知码原样返回，便于排查埋点笔误）
     */
    public static function label(string $opCode): string
    {
        $m = self::get($opCode);
        return $m ? $m['label'] : $opCode;
    }

    /**
     * 来源端中文
     */
    public static function sourceLabel(string $source): string
    {
        $map = [
            self::SRC_PLATFORM => '平台端',
            self::SRC_MERCHANT => '商户端',
            self::SRC_STAFF    => '员工端',
            self::SRC_API      => '接口',
            self::SRC_CRON     => '定时任务',
            self::SRC_SYSTEM   => '系统',
        ];
        return $map[$source] ?? ($source === '' ? '未知' : $source);
    }
}
