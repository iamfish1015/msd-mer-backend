<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · 商户员工权限体系 P0（2026-12-18）
// | 唯一判权入口：merchantPerm(code)（fail-closed）
// | 依据：_inbox/B1/V5.1-商户员工权限体系方案-20261217/02-权限模型（核心）.md
// |   - 9 域 45 权限码（代码常量，不落表：码=代码里有没有这条业务能力）
// |   - 6 个红线码 RED_LINE_CODES：永不授予子账号（先查红线，再查 perms_json）
// |   - 店主不可剥夺：staff.role=1 或 role_key='owner' 直接放行（不看 perms_json）
// |   - fail-closed：任何异常/未知码/解析失败一律 FALSE，绝不异常放行
// | 判定顺序（02 §五）：
// |   1 staff 行（uid+is_del=0，mer_id 由 token 反查）
// |   2 无行 → FALSE
// |   3 role=1 / role_key=owner → TRUE
// |   4 code ∈ RED_LINE_CODES → FALSE（+ 写 staff_log action=perm_denied）
// |   5 code ∈ perms_json → TRUE
// |   6 其他 → FALSE
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use app\common\repositories\meishida\MerchantProductRepository;
use think\facade\Db;

class MerchantPermService
{
    /** 超级权限标记：店主（merchant_role.is_owner=1 / role=1）天然全权，不需要出现在 perms_json */
    public const ALL = '__ALL__';

    /** 新员工默认权限（老板 2026-12-17 拍板） */
    public const DEFAULT_STAFF_PERMS = ['product.view', 'product.edit'];

    /** 红线：永不授予子账号（02 §三）；店主天然通过（判定顺序第 3 步在前） */
    public const RED_LINE_CODES = [
        'profit.confirm',
        'profit.line.edit',
        'withdraw.view',
        'shop.subject.edit',
        'staff.perm.edit',
        'staff.commission.edit',
    ];

    /**
     * 权限码目录：code => [name, domain, domain_name, scope, grantable, high_sensitive, phase, landing]
     * phase：P0=本期接管校验；P1/P2=目录先列出、UI 标注"未生效"；red=红线（永不可授予）
     * scope：all=本店全部；self=仅自己（P2）；— = 不适用
     */
    public const CATALOG = [
        // ---- 2.1 商品 product（6）----
        'product.view' => ['name' => '查看商品', 'domain' => 'product', 'domain_name' => '商品', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '商品列表/商品详情'],
        'product.edit' => ['name' => '编辑商品（图文/规格/库存，不含价格成本）', 'domain' => 'product', 'domain_name' => '商品', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '商品新增/编辑'],
        'product.price.edit' => ['name' => '改价（售价/档位价/起订量）', 'domain' => 'product', 'domain_name' => '商品', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '价格区/档位价'],
        'product.cost.view' => ['name' => '查看成本价（高敏）', 'domain' => 'product', 'domain_name' => '商品', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P1', 'landing' => '成本回显/毛利测算'],
        'product.publish' => ['name' => '提交审核/上下架', 'domain' => 'product', 'domain_name' => '商品', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '商品列表上下架'],
        'product.import' => ['name' => '批量导入/采集/代录', 'domain' => 'product', 'domain_name' => '商品', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '录入门户/导入'],

        // ---- 2.2 订单 order（6）----
        'order.view' => ['name' => '查看订单（含金额）', 'domain' => 'order', 'domain_name' => '订单', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '订单管理/订单详情'],
        'order.customer.view' => ['name' => '查看买家手机/收货地址（高敏）', 'domain' => 'order', 'domain_name' => '订单', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P1', 'landing' => '订单详情收货块'],
        'order.ship' => ['name' => '发货（快递/自配送/同城）', 'domain' => 'order', 'domain_name' => '订单', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '发货/同城打单'],
        'order.price.edit' => ['name' => '订单改价（卖家报价）', 'domain' => 'order', 'domain_name' => '订单', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '订单协商价'],
        'order.verify' => ['name' => '核销/核销记录', 'domain' => 'order', 'domain_name' => '订单', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '核销订单'],
        'order.export' => ['name' => '导出订单', 'domain' => 'order', 'domain_name' => '订单', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P2', 'landing' => '订单导出'],

        // ---- 2.10 打单打印 print（V5.13 本批新增，5 码）----
        'print.device.view' => ['name' => '查看打印机（只读，不含任何密钥）', 'domain' => 'print', 'domain_name' => '打单打印', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '我的打印机'],
        'print.task.view' => ['name' => '查看打单任务与打印留痕', 'domain' => 'print', 'domain_name' => '打单打印', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '打单任务列表/日志'],
        'print.task.create' => ['name' => '发起打印（拣货单/交接单/回单）', 'domain' => 'print', 'domain_name' => '打单打印', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '打单中心/批量打印'],
        'print.reprint' => ['name' => '打单/补打（同单据前 3 次）', 'domain' => 'print', 'domain_name' => '打单打印', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '补打按钮'],
        'print.reprint_override' => ['name' => '超限补打放行（主管：第 4 次起，必须写原因）', 'domain' => 'print', 'domain_name' => '打单打印', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P0', 'landing' => '第 4 次补打弹窗（主管授权）'],

        // ---- 2.3 售后 after_sale（2）----
        'after_sale.view' => ['name' => '查看售后单', 'domain' => 'after_sale', 'domain_name' => '售后', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '售后审核列表/详情'],
        'after_sale.audit' => ['name' => '售后审核（含核定退款金额）', 'domain' => 'after_sale', 'domain_name' => '售后', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P1', 'landing' => '售后审核动作'],

        // ---- 2.4 履约 delivery（4）----
        'delivery.view' => ['name' => '查看同城订单/配送单/轨迹', 'domain' => 'delivery', 'domain_name' => '履约', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '同城订单/配送单'],
        'delivery.print' => ['name' => '同城打单/补打', 'domain' => 'delivery', 'domain_name' => '履约', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '同城打单'],
        'delivery.track.write' => ['name' => '写配送轨迹节点', 'domain' => 'delivery', 'domain_name' => '履约', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '履约工作台'],
        'delivery.config' => ['name' => '自配送设置（运费/范围/时段）', 'domain' => 'delivery', 'domain_name' => '履约', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '自配送设置'],

        // ---- 2.5 消息客服 kefu（4）----
        'kefu.view' => ['name' => '查看买家会话（列表+历史）', 'domain' => 'kefu', 'domain_name' => '消息客服', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '客服消息'],
        'kefu.reply' => ['name' => '回复买家', 'domain' => 'kefu', 'domain_name' => '消息客服', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '会话输入框/回复接口'],
        'kefu.read' => ['name' => '打开会话即置已读', 'domain' => 'kefu', 'domain_name' => '消息客服', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '打开会话/置已读'],
        'msg.view' => ['name' => '查看本店站内通知', 'domain' => 'kefu', 'domain_name' => '消息客服', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '消息中心/通知'],

        // ---- 2.6 分润财务 profit（7）----
        'profit.view' => ['name' => '查看分润比例/合作线', 'domain' => 'profit', 'domain_name' => '分润财务', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '我的分润'],
        'profit.bill.view' => ['name' => '查看分润账单', 'domain' => 'profit', 'domain_name' => '分润财务', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '分润账单'],
        'profit.export' => ['name' => '导出分润账单', 'domain' => 'profit', 'domain_name' => '分润财务', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P2', 'landing' => '账单导出'],
        'profit.confirm' => ['name' => '确认平台分润变更（红线·仅店主）', 'domain' => 'profit', 'domain_name' => '分润财务', 'scope' => '-', 'grantable' => false, 'high_sensitive' => true, 'phase' => 'red', 'landing' => '待确认分润确认/拒绝'],
        'profit.line.edit' => ['name' => '设置/增删职人合作线与比例（红线·仅店主）', 'domain' => 'profit', 'domain_name' => '分润财务', 'scope' => '-', 'grantable' => false, 'high_sensitive' => true, 'phase' => 'red', 'landing' => '改职人比例/合作线'],
        'finance.recon.view' => ['name' => '查看财务对账/资金流水', 'domain' => 'profit', 'domain_name' => '分润财务', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '财务对账/资金流水'],
        'withdraw.view' => ['name' => '提现/结算账户（红线·仅店主）', 'domain' => 'profit', 'domain_name' => '分润财务', 'scope' => '-', 'grantable' => false, 'high_sensitive' => true, 'phase' => 'red', 'landing' => '提现/结算账户'],

        // ---- 2.7 客户数据 customer（6）----
        'customer.view' => ['name' => '查看客户列表/行为（脱敏）', 'domain' => 'customer', 'domain_name' => '客户数据', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '客户列表/详情'],
        'customer.phone.view' => ['name' => '查看买家手机/地址（高敏）', 'domain' => 'customer', 'domain_name' => '客户数据', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P2', 'landing' => '客户详情'],
        'customer.edit' => ['name' => '客户备注/标签/限购', 'domain' => 'customer', 'domain_name' => '客户数据', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '客户备注/限购'],
        'customer.assign' => ['name' => '指派客户归属（高敏）', 'domain' => 'customer', 'domain_name' => '客户数据', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => true, 'phase' => 'P1', 'landing' => '客户归属'],
        'invite.view' => ['name' => '查看邀请码/员工码', 'domain' => 'customer', 'domain_name' => '客户数据', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '邀请码/员工码'],
        'invite.create' => ['name' => '新建/停用邀请码', 'domain' => 'customer', 'domain_name' => '客户数据', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '邀请码管理'],

        // ---- 2.8 店铺设置 shop（6）----
        'shop.view' => ['name' => '查看店铺资料', 'domain' => 'shop', 'domain_name' => '店铺设置', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '店铺资料'],
        'shop.edit' => ['name' => '编辑店铺资料/图集/定位（提交审核）', 'domain' => 'shop', 'domain_name' => '店铺设置', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '店铺资料/图集'],
        'shop.cert' => ['name' => '提交店铺认证', 'domain' => 'shop', 'domain_name' => '店铺设置', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '认证中心'],
        'shop.subject.edit' => ['name' => '店铺主体资料（红线·平台受理台维护）', 'domain' => 'shop', 'domain_name' => '店铺设置', 'scope' => '-', 'grantable' => false, 'high_sensitive' => true, 'phase' => 'red', 'landing' => '营业执照/法人/结算账户'],
        'marketing.view' => ['name' => '查看公告/广告/限购/拿样', 'domain' => 'shop', 'domain_name' => '店铺设置', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P2', 'landing' => '内容管理'],
        'marketing.edit' => ['name' => '编辑营销内容', 'domain' => 'shop', 'domain_name' => '店铺设置', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P2', 'landing' => '公告/拿样/限购'],

        // ---- 2.9 员工管理 staff（4）----
        'staff.view' => ['name' => '查看员工列表/变更日志', 'domain' => 'staff', 'domain_name' => '员工管理', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P0', 'landing' => '员工列表'],
        'staff.perm.edit' => ['name' => '新增/编辑员工权限/停用（红线·仅店主）', 'domain' => 'staff', 'domain_name' => '员工管理', 'scope' => '-', 'grantable' => false, 'high_sensitive' => true, 'phase' => 'red', 'landing' => '员工与权限写操作'],
        'staff.commission.view' => ['name' => '查看员工提成台账', 'domain' => 'staff', 'domain_name' => '员工管理', 'scope' => 'all', 'grantable' => true, 'high_sensitive' => false, 'phase' => 'P1', 'landing' => '提成台账'],
        'staff.commission.edit' => ['name' => '设置员工提成规则（红线·仅店主）', 'domain' => 'staff', 'domain_name' => '员工管理', 'scope' => '-', 'grantable' => false, 'high_sensitive' => true, 'phase' => 'red', 'landing' => '提成设置'],
    ];

    /** 5 个预置模板（DB 缺行/未建表时的代码兜底；DB 为真源，运营可改描述不发版） */
    public const PRESET_ROLES = [
        'owner' => [
            'name' => '店主', 'intro' => '这家店是我的：所有功能都能用，任何设置都改得动',
            'perms' => [self::ALL], 'is_owner' => 1,
        ],
        'operator' => [
            'name' => '运营', 'intro' => '管商品、订单、发货、消息，能看分润和账单；不能改分润比例、不能管员工',
            'perms' => [
                'product.view', 'product.edit', 'product.price.edit', 'product.cost.view', 'product.publish', 'product.import',
                'order.view', 'order.customer.view', 'order.ship', 'order.price.edit', 'order.verify', 'order.export',
                'after_sale.view', 'after_sale.audit',
                'delivery.view', 'delivery.print', 'delivery.track.write', 'delivery.config',
                'kefu.view', 'kefu.reply', 'kefu.read', 'msg.view',
                'profit.view', 'profit.bill.view',
                'customer.view', 'customer.edit', 'invite.view', 'invite.create',
                'shop.view', 'shop.edit', 'marketing.view', 'marketing.edit', 'staff.view',
            ], 'is_owner' => 0,
        ],
        'service' => [
            'name' => '客服', 'intro' => '只跟买家打交道：消息、售后、看订单；不能改商品、不能发货、不能看分润',
            'perms' => [
                'product.view', 'order.view', 'order.customer.view', 'after_sale.view', 'after_sale.audit',
                'kefu.view', 'kefu.reply', 'kefu.read', 'msg.view',
                'customer.view', 'customer.edit', 'delivery.view', 'shop.view',
            ], 'is_owner' => 0,
        ],
        'warehouse' => [
            'name' => '仓配', 'intro' => '只管履约：看订单、发货、打单、写轨迹、配自配送；商品只能看',
            'perms' => [
                'product.view', 'order.view', 'order.customer.view', 'order.ship', 'order.verify',
                'delivery.view', 'delivery.print', 'delivery.track.write', 'delivery.config', 'msg.view',
            ], 'is_owner' => 0,
        ],
        'viewer' => [
            'name' => '财务/只读', 'intro' => '什么都能看、什么都不能改；默认含分润/账单/财务对账（取消这 3 项即纯只读）',
            'perms' => [
                'product.view', 'order.view', 'after_sale.view', 'delivery.view', 'msg.view',
                'customer.view', 'shop.view', 'profit.view', 'profit.bill.view', 'finance.recon.view', 'staff.view',
            ], 'is_owner' => 0,
        ],
    ];

    /** 旧能力码 → 新权限码（02 §六：MerchantProductRepository::staff() 12 处调用不动） */
    public const LEGACY_CAP_MAP = [
        'product_write' => 'product.edit',
        'product_view' => 'product.view',
        'order_write' => 'order.ship',
        'order_view' => 'order.view',
        'crm_write' => 'customer.edit',
        'crm_view' => 'customer.view',
        'invite_write' => 'invite.create',
        'invite_view' => 'invite.view',
        'aftersale_write' => 'after_sale.audit',
        'aftersale_view' => 'after_sale.view',
        'finance_view' => 'profit.bill.view',
        'dashboard_view' => 'order.view',
        'kefu_reply' => 'kefu.reply',
        'kefu_view' => 'kefu.view',
    ];

    /** 请求内 memo（同一请求同一 uid+mer 只查一次；跨请求不缓存 → 改权限立即生效） */
    private static array $memo = [];

    /** 配置 memo */
    private static array $cfg = [];

    /**
     * 当前请求对象弱引用（2026-12-20 · mer-perm-custom）
     * ------------------------------------------------------------------
     * 背景：本类 $memo/$cfg 是 static。php-fpm 每请求重置进程，自然「请求内」；
     * 但生产用 swoole 常驻 worker（php think swoole），static 会跨请求残留 ——
     * 店主刚改完员工权限，该 staff 行可能在 worker 里一直是旧快照（最多到 worker 重启），
     * 违背「改权限立即生效」。这里用 WeakReference 识别「换请求了」→ 清空 memo。
     * 弱引用不持有 Request（不阻止回收、不跨请求泄漏内存）；无 WeakReference 时退化为
     * 原静态行为（php-fpm 下无影响）。
     */
    private static $reqRef = null;

    /** 换请求则重置请求内 memo（swoole 常驻安全；php-fpm 下每次都是新对象，等价无操作） */
    private static function ensureFreshRequest(): void
    {
        try {
            $req = app('request');
        } catch (\Throwable $e) {
            return;
        }
        if (!is_object($req)) return;
        try {
            $cur = self::$reqRef ? self::$reqRef->get() : null;
            if ($cur === $req) return;
            self::$memo = [];
            self::$cfg = [];
            self::$reqRef = \WeakReference::create($req);
        } catch (\Throwable $e) {
            // 无 WeakReference：保持原静态语义
        }
    }

    // ==================================================================
    // 判定
    // ==================================================================

    /**
     * 唯一判权入口（fail-closed）
     * @param int $uid 小程序买家 uid（= meishida_merchant_staff.uid）
     * @param string $code 新权限码（产品/订单/...），也接受旧能力码（自动映射）
     */
    public function can(int $uid, string $code, int $merId = 0): bool
    {
        try {
            if ($uid <= 0 || $code === '') return false;
            $row = $this->staffRow($uid, $merId);
            if (!$row) return false;
            return $this->canWithRow($row, $code);
        } catch (\Throwable $e) {
            // fail-closed：判权异常一律拒绝
            return false;
        }
    }

    /**
     * 用已取出的 staff 行判权（避免二次查库）
     * @param array $row meishida_merchant_staff 行
     */
    public function canWithRow(array $row, string $code): bool
    {
        try {
            $code = self::normalizeCode($code);
            if ($code === '') return false;

            // 3. 店主不可剥夺（旧 role=1 / 新 role_key=owner）
            if ((int)($row['role'] ?? 0) === 1 || (string)($row['role_key'] ?? '') === 'owner') {
                return true;
            }

            $uid = (int)($row['uid'] ?? 0);
            $merId = (int)($row['mer_id'] ?? 0);

            // 4. 红线码永不授予子账号（即使 SQL 塞进 perms_json 也拒绝）
            if (self::isRedLine($code)) {
                $this->tryLog($merId, $uid, 'perm_denied', 0, 'redline:' . $code);
                return false;
            }

            // legacy 模式：回落旧 role 语义（role=1 全权；role=2 只读=只放 *_view 类读码）
            if ($this->mode() === 'legacy') {
                if ((int)($row['role'] ?? 0) === 1) return true;
                return $this->isReadOnlyCode($code);
            }

            // 未配置快照（新列默认空：DDL 已执行但数据迁移未跑/新行未初始化）→ 回落旧只读语义
            // 即：role=2 只读（读码可过、写码拒绝）；**不含分润/账单/财务对账**（老板核心诉求"禁看分润"，
            // 与 05-迁移 §二 general 的 8 码最保守口径一致）→ 部署顺序无关，且迁移前更严不会越权。
            if (trim((string)($row['perms_json'] ?? '')) === '') {
                return $this->isUnconfiguredReadCode($code);
            }

            // 5. 码集命中
            $perms = $this->decodePerms($row['perms_json'] ?? '');
            if (in_array(self::ALL, $perms, true)) return true;
            if (in_array($code, $perms, true)) return true;

            // 6. 其他 → 拒绝
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 失败即抛：$needPerm = code（新码/旧码）
     * 文案保留「无权限/无此权限」关键词（MP msg-util.js 靠它做只读降级）
     */
    public function assert(int $uid, string $code, int $merId = 0): void
    {
        if ($this->can($uid, $code, $merId)) return;
        throw new ValidateException($this->denyMessage($code));
    }

    /** 403 响应体（新接口用：HTTP 403 + 结构化 code） */
    public function denyPayload(string $code): array
    {
        $code = self::normalizeCode($code);
        $info = self::CATALOG[$code] ?? null;
        return [
            'status' => 403,
            'code' => 'MERCHANT_PERM_DENIED',
            'missing' => $code,
            'msg' => $this->denyMessage($code),
            'name' => $info['name'] ?? $code,
        ];
    }

    public function denyMessage(string $code): string
    {
        $code = self::normalizeCode($code);
        $name = self::CATALOG[$code]['name'] ?? $code;
        // 文案关键词「无此权限」保留
        return '无此权限：「' . $name . '」。请让店主在『员工与权限』里勾选后重试。';
    }

    /**
     * 取员工完整权限快照（两端共用）
     * @return array{uid:int,mer_id:int,role_key:string,is_owner:bool,perms:array,caps:array,perm_version:int,role:int}
     */
    public function permsOf(int $uid, int $merId = 0): array
    {
        try {
            $row = $this->staffRow($uid, $merId);
            if (!$row) return $this->emptyPerms($uid, 0);
            return $this->permsOfRow($row);
        } catch (\Throwable $e) {
            return $this->emptyPerms($uid, 0);
        }
    }

    public function permsOfRow(array $row): array
    {
        $uid = (int)($row['uid'] ?? 0);
        $merId = (int)($row['mer_id'] ?? 0);
        $isOwner = ((int)($row['role'] ?? 0) === 1) || ((string)($row['role_key'] ?? '') === 'owner');
        $roleKey = (string)($row['role_key'] ?? '');
        if ($roleKey === '') $roleKey = $isOwner ? 'owner' : 'viewer';
        $perms = $isOwner ? $this->grantableCodes() : $this->decodePerms($row['perms_json'] ?? '');
        // 红线码无论如何不出现在下发码集里（UI 不渲染勾选框）
        $perms = array_values(array_filter($perms, static fn($c) => !self::isRedLine((string)$c)));
        $perms = array_values(array_unique(array_filter($perms, static fn($c) => isset(self::CATALOG[(string)$c]))));
        return [
            'uid' => $uid,
            'mer_id' => $merId,
            'role' => (int)($row['role'] ?? 0),
            'role_key' => $roleKey,
            'is_owner' => $isOwner,
            'perms' => $perms,
            'caps' => $this->capsMap($perms, $isOwner),
            'perm_version' => (int)($row['perm_version'] ?? 1),
        ];
    }

    private function emptyPerms(int $uid, int $merId): array
    {
        return [
            'uid' => $uid, 'mer_id' => $merId, 'role' => 0, 'role_key' => '', 'is_owner' => false,
            'perms' => [], 'caps' => $this->capsMap([], false), 'perm_version' => 1,
        ];
    }

    /** 兼容旧前端的 caps（02 §六 / 03 §3.1）；全部由码派生 */
    public function capsMap(array $perms, bool $isOwner): array
    {
        $has = static function (string $code) use ($perms, $isOwner): bool {
            return $isOwner || in_array($code, $perms, true);
        };
        return [
            // 门户 6 位
            'can_product' => $has('product.edit'),
            'can_submit' => $has('product.edit'),
            'can_import' => $has('product.import'),
            'can_price' => $has('product.price.edit'),
            'can_cost' => $has('product.cost.view'),
            'can_delete' => $has('product.edit'),
            // MP 旧 4 位（user.js 兼容）
            'can_invite' => $has('invite.create'),
            'can_dashboard' => $has('order.view') || $has('profit.view'),
            'can_crm' => $has('customer.view'),
            'can_dashboard_view' => $has('order.view'),
            // V5 客服
            'can_kefu_view' => $has('kefu.view'),
            'can_kefu_reply' => $has('kefu.reply'),
            'can_kefu_read' => $has('kefu.read'),
            // 商品写
            'can_product_publish' => $has('product.publish'),
            // 员工
            'can_staff_view' => $has('staff.view'),
            // 红线（UI 一律灰）
            'can_profit_confirm' => false,
            'can_profit_line_edit' => false,
            'can_staff_perm_edit' => false,
        ];
    }

    // ==================================================================
    // 码集净化 / 目录
    // ==================================================================

    /**
     * 写接口净化：去重、去未知码、去红线码、去 __ALL__（子账号永远不能拿全权）
     * @param array|string|null $raw
     * @return array{perms:array,removed:array}
     */
    public function sanitize($raw): array
    {
        $list = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        $out = [];
        $removed = [];
        foreach ($list as $c) {
            $c = is_string($c) ? trim($c) : '';
            if ($c === '' || $c === self::ALL) {
                if ($c === self::ALL) $removed[] = self::ALL;
                continue;
            }
            if (!isset(self::CATALOG[$c])) { $removed[] = $c; continue; }
            if (self::isRedLine($c)) { $removed[] = $c; continue; }
            if (!in_array($c, $out, true)) $out[] = $c;
        }
        return ['perms' => $out, 'removed' => $removed];
    }

    public function catalog(): array
    {
        $out = [];
        foreach (self::CATALOG as $code => $info) {
            $out[] = array_merge(['code' => $code], $info);
        }
        return $out;
    }

    /** 目录按域分组（UI 勾选面板直接用） */
    public function domains(): array
    {
        $map = [];
        foreach (self::CATALOG as $code => $info) {
            $d = $info['domain'];
            if (!isset($map[$d])) {
                $map[$d] = ['domain' => $d, 'domain_name' => $info['domain_name'], 'codes' => []];
            }
            $map[$d]['codes'][] = array_merge(['code' => $code], $info);
        }
        return array_values($map);
    }

    /** 可授予码（店主全权展开用；不含红线） */
    public function grantableCodes(): array
    {
        $out = [];
        foreach (self::CATALOG as $code => $info) {
            if (!empty($info['grantable']) && !self::isRedLine($code)) $out[] = $code;
        }
        return $out;
    }

    public static function isRedLine(string $code): bool
    {
        return in_array($code, self::RED_LINE_CODES, true);
    }

    /** 新码原样返回；旧能力码映射成新码；未知返回 '' */
    public static function normalizeCode(string $code): string
    {
        $code = trim($code);
        if ($code === '') return '';
        if (isset(self::CATALOG[$code])) return $code;
        if (isset(self::LEGACY_CAP_MAP[$code])) return self::LEGACY_CAP_MAP[$code];
        return '';
    }

    /** role=2 只读语义下可放行的读码（legacy 回落用） */
    private function isReadOnlyCode(string $code): bool
    {
        $readCodes = [
            'product.view', 'order.view', 'after_sale.view', 'delivery.view',
            'kefu.view', 'msg.view', 'profit.view', 'profit.bill.view',
            'finance.recon.view', 'customer.view', 'shop.view', 'staff.view',
            'marketing.view', 'invite.view', 'staff.commission.view',
        ];
        return in_array($code, $readCodes, true);
    }

    /**
     * 未配置快照（perms_json 为空）时的最保守读码集合：
     * 保留"能干活/能看"的读码，**剔除全部与钱相关的读码**（profit.view / profit.bill.view / finance.recon.view），
     * 对齐 05-迁移 §二 general→8 码口径，也让"禁看分润"在迁移完成前就成立。
     */
    private function isUnconfiguredReadCode(string $code): bool
    {
        $readCodes = [
            'product.view', 'order.view', 'after_sale.view', 'delivery.view',
            'kefu.view', 'msg.view', 'customer.view', 'shop.view', 'staff.view',
            'marketing.view', 'invite.view', 'staff.commission.view',
        ];
        return in_array($code, $readCodes, true);
    }

    // ==================================================================
    // 数据读取（只读；写操作在 MerchantStaffPermRepository）
    // ==================================================================

    /**
     * staff 行（uid+is_del=0；mer_id 由 token 反查，不接受可越权参数）
     *
     * scope-batch2（2026-12-20）：$merId 缺省（=0）时原实现 `order('role asc,id asc')->find()`
     * 取第一条绑定 —— 一账号多店（uid18）会让「我是谁 / 我的权限」快照与判权整体落到非店主店。
     * 现缺省路径统一委托 MerchantProductRepository::resolveMerchantScope()（fail-closed）：
     *   唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS（显式 $merId 优先级最高，行为不变）。
     * 契约保持：无任何绑定仍返回 null（纯买家 → 空码集），真歧义原样抛出（由 can()/permsOf()
     * 既有的 fail-closed 降级接住，绝不静默挑一家店）。$withDeleted=true（离职行回溯）保持旧语义。
     */
    public function staffRow(int $uid, int $merId = 0, bool $withDeleted = false): ?array
    {
        if ($uid <= 0) return null;
        self::ensureFreshRequest();
        if ($merId <= 0 && !$withDeleted) {
            try {
                $merId = app()->make(MerchantProductRepository::class)->resolveMerchantScope($uid);
            } catch (ValidateException $e) {
                if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                    throw $e;
                }
                return null;
            }
        }
        $key = $uid . ':' . $merId . ':' . ($withDeleted ? 1 : 0);
        if (array_key_exists($key, self::$memo)) return self::$memo[$key];
        $q = Db::name('meishida_merchant_staff')->where('uid', $uid);
        if ($merId > 0) $q->where('mer_id', $merId);
        if (!$withDeleted) $q->where('is_del', 0);
        $row = $q->order('role asc,id asc')->find();
        return self::$memo[$key] = ($row ?: null);
    }

    public static function forgetMemo(): void
    {
        self::$memo = [];
        self::$cfg = [];
    }
    /** 解析 perms_json（失败返回 []，不抛） */
    public function decodePerms($raw): array
    {
        if (is_array($raw)) return array_values(array_filter($raw, 'is_string'));
        if (!is_string($raw) || trim($raw) === '') return [];
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return [];
        return array_values(array_filter($decoded, 'is_string'));
    }

    // ==================================================================
    // 开关（存 eb_system_config，运营可改，不发版；缺省=安全值）
    //   merchant_perm_mode    legacy|v2   缺省 v2
    //   merchant_perm_enforce 0|1         缺省 1（=真拦截；观察期置 0 只裁剪菜单）
    // ==================================================================

    public function mode(): string
    {
        $v = $this->cfg('merchant_perm_mode');
        return $v === 'legacy' ? 'legacy' : 'v2';
    }

    public function enforce(): bool
    {
        $v = $this->cfg('merchant_perm_enforce', '1');
        return (string)$v !== '0';
    }

    private function cfg(string $key, string $default = ':'): string
    {
        self::ensureFreshRequest();
        if (isset(self::$cfg[$key])) return self::$cfg[$key];
        $val = $default;
        try {
            // CRMEB 配置值在 eb_system_config_value(config_key,value,mer_id)，mer_id=0 为全局
            $dbVal = Db::name('system_config_value')
                ->where('config_key', $key)->where('mer_id', 0)->value('value');
            if ($dbVal !== null && $dbVal !== '') $val = (string)$dbVal;
        } catch (\Throwable $e) {
            // 配置读失败用缺省值
        }
        return self::$cfg[$key] = $val;
    }

    // ==================================================================
    // PC（/mer）上下文：level=0 主账号=店主全权；level>0 无 staff 映射时 fail-closed
    // ==================================================================

    /**
     * PC 请求判权（P0：生产 35/35 level=0 店主 → 全权；level>0 子账号 P2 才启用，先 fail-closed）
     * @param array $admin adminInfo 归一化数组（含 level/admin_id/mer_id）
     */
    public function canPc(array $admin, string $code): bool
    {
        try {
            $code = self::normalizeCode($code);
            if ($code === '') return false;
            if ((int)($admin['level'] ?? 1) === 0) {
                // 店主（主账号）：任何码（含红线）天然通过
                return true;
            }
            // P0 不开 PC 子账号：level>0 一律拒绝（fail-closed；P2 用 staff_uid 映射同一份 perms_json）
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function assertPc(array $admin, string $code): void
    {
        if ($this->canPc($admin, $code)) return;
        throw new ValidateException($this->denyMessage($code));
    }

    // ==================================================================
    // 审计（复用 eb_meishida_staff_log；失败不阻断主流程）
    // ==================================================================

    public function tryLog(int $merId, int $uid, string $action, int $operatorUid = 0, string $reason = '', int $role = 2): void
    {
        try {
            Db::name('meishida_staff_log')->insert([
                'mer_id' => $merId,
                'uid' => $uid,
                'role' => $role,
                'action' => mb_substr($action, 0, 16),
                'operator_type' => 'merchant',
                'operator_uid' => $operatorUid,
                'reason' => mb_substr($reason, 0, 255),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不影响判权/主流程
        }
    }
}
